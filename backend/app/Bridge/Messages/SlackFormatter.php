<?php

namespace App\Bridge\Messages;

/**
 * Text conversion between WhatsApp formatting and Slack mrkdwn. Both use *bold*, _italic_, ~strike~ and `code`,
 * so mostly links, mentions and HTML-style escaping need translating.
 */
class SlackFormatter
{
    /** WhatsApp -> Slack: escape the three control characters Slack requires. */
    public function toSlack(string $text): string
    {
        return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $text);
    }

    /**
     * Slack -> WhatsApp.
     *
     * @param  callable(string): ?string|null  $memberName  resolves a member id (U…) to a display name
     */
    public function toWhatsApp(string $text, ?callable $memberName = null): string
    {
        $text = preg_replace_callback('/<([^<>]+)>/', function ($m) use ($memberName) {
            [$target, $label] = array_pad(explode('|', $m[1], 2), 2, null);

            return match (true) {
                str_starts_with($target, '@') => '@'.($label ?: ($memberName ? ($memberName(substr($target, 1)) ?? substr($target, 1)) : substr($target, 1))),
                str_starts_with($target, '#') => '#'.($label ?: substr($target, 1)),
                str_starts_with($target, '!') => '@'.($label ?: explode('^', substr($target, 1))[0]),
                $label !== null && $label !== '' && $label !== $target => "{$label} ({$target})",
                default => preg_replace('/^mailto:/', '', $target),
            };
        }, $text) ?? $text;
        // Agents that answer in standard Markdown: **bold** and [label](url).
        $text = preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/u', '$1 ($2)', $text) ?? $text;

        return str_replace(['&lt;', '&gt;', '&amp;'], ['<', '>', '&'], $text);
    }

    /** Plain text of Block Kit content, for messages whose "text" fallback is empty. */
    public function textFromBlocks(array $blocks): string
    {
        $parts = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? '';
            if ($type === 'section' || $type === 'header') {
                $parts[] = (string) ($block['text']['text'] ?? '');
                foreach ($block['fields'] ?? [] as $f) {
                    $parts[] = (string) ($f['text'] ?? '');
                }
            } elseif ($type === 'markdown') {
                $parts[] = (string) ($block['text'] ?? '');
            } elseif ($type === 'context') {
                foreach ($block['elements'] ?? [] as $e) {
                    $parts[] = (string) ($e['text'] ?? '');
                }
            } elseif ($type === 'rich_text') {
                $parts[] = $this->richText($block['elements'] ?? []);
            }
        }

        return trim(implode("\n\n", array_filter(array_map('trim', $parts), fn ($p) => $p !== '')));
    }

    private function richText(array $elements): string
    {
        $out = '';
        foreach ($elements as $e) {
            $type = $e['type'] ?? '';
            $out .= match ($type) {
                'text' => $this->styled((string) ($e['text'] ?? ''), $e['style'] ?? []),
                'link' => isset($e['text']) && $e['text'] !== $e['url'] ? "{$e['text']} ({$e['url']})" : (string) ($e['url'] ?? ''),
                'emoji' => isset($e['unicode']) ? implode('', array_map(fn ($h) => mb_chr(hexdec($h)), explode('-', $e['unicode']))) : ':'.($e['name'] ?? '').':',
                'user' => '@'.($e['user_id'] ?? ''),
                'channel' => '#'.($e['channel_id'] ?? ''),
                'rich_text_section', 'rich_text_quote' => $this->richText($e['elements'] ?? [])."\n",
                'rich_text_preformatted' => "```\n".$this->richText($e['elements'] ?? [])."\n```\n",
                'rich_text_list' => implode('', array_map(fn ($item) => '• '.trim($this->richText($item['elements'] ?? []))."\n", $e['elements'] ?? [])),
                default => '',
            };
        }

        return $out;
    }

    private function styled(string $text, array $style): string
    {
        if (trim($text) === '') {
            return $text;
        }
        foreach (['code' => '`', 'strike' => '~', 'italic' => '_', 'bold' => '*'] as $key => $mark) {
            if ($style[$key] ?? false) {
                $text = $mark.$text.$mark;
            }
        }

        return $text;
    }
}

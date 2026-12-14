<?php

namespace App\Bridge\Messages;

/**
 * Converts Telegram message entities (UTF-16 offsets) to WhatsApp inline formatting.
 */
class TelegramFormatter
{
    private const WRAP = [
        'bold' => ['*', '*'],
        'italic' => ['_', '_'],
        'strikethrough' => ['~', '~'],
        'code' => ['`', '`'],
        'pre' => ["```", "```"],
    ];

    public function toWhatsApp(string $text, array $entities): string
    {
        if (! $entities) {
            return $text;
        }
        $u16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        $inserts = []; // utf16 offset => [prefix strings..., suffix strings...]
        foreach ($entities as $e) {
            $start = (int) $e['offset'];
            $end = $start + (int) $e['length'];
            if (isset(self::WRAP[$e['type']])) {
                [$open, $close] = self::WRAP[$e['type']];
                $inserts[$start]['open'][] = $open;
                $inserts[$end]['close'][] = $close;
            } elseif ($e['type'] === 'text_link' && ! empty($e['url'])) {
                $inserts[$end]['close'][] = ' ('.$e['url'].')';
            }
        }
        ksort($inserts);
        $out = '';
        $pos = 0;
        foreach ($inserts as $offset => $ins) {
            $out .= mb_convert_encoding(substr($u16, $pos * 2, ($offset - $pos) * 2), 'UTF-8', 'UTF-16LE');
            $out .= implode('', array_reverse($ins['close'] ?? [])).implode('', $ins['open'] ?? []);
            $pos = $offset;
        }

        return $out.mb_convert_encoding(substr($u16, $pos * 2), 'UTF-8', 'UTF-16LE');
    }
}

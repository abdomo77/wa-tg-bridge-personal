<?php

namespace App\Bridge\Support;

use RuntimeException;

/**
 * Normalized provider failure. Never include tokens, phone numbers or message bodies in the message.
 */
class ProviderException extends RuntimeException
{
    public function __construct(
        public readonly string $provider,
        string $message,
        public readonly string $errorCode = 'provider_error',
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }

    public static function fromTelegram(int $status, ?array $body): self
    {
        $desc = (string) ($body['description'] ?? 'Telegram API error');
        $retryAfter = isset($body['parameters']['retry_after']) ? (int) $body['parameters']['retry_after'] : null;
        $code = match (true) {
            $status === 429 => 'rate_limited',
            $status === 403 => 'forbidden', // e.g. bot-to-bot mode disabled, bot blocked us
            str_contains(strtolower($desc), 'chat not found') => 'chat_not_found',
            $status >= 500 => 'provider_unavailable',
            default => 'telegram_error',
        };

        return new self('telegram', mb_substr($desc, 0, 300), $code, $status === 429 || $status >= 500, $retryAfter, $status);
    }

    public static function fromWhatsApp(int $status, ?array $body): self
    {
        $err = $body['error'] ?? [];
        $metaCode = (int) ($err['code'] ?? 0);
        $msg = (string) ($err['error_data']['details'] ?? $err['message'] ?? 'WhatsApp API error');
        $code = match (true) {
            $metaCode === 131047 => 'window_expired',          // re-engagement message required
            in_array($metaCode, [130429, 131056, 80007, 4, 613], true) => 'rate_limited',
            $metaCode === 131026 => 'undeliverable',
            $metaCode === 190 => 'auth_error',
            $status >= 500 => 'provider_unavailable',
            default => 'whatsapp_error',
        };
        $retryable = $code === 'rate_limited' || $code === 'provider_unavailable' || $status === 429;

        return new self('whatsapp', mb_substr("[{$metaCode}] {$msg}", 0, 300), $code, $retryable, $retryable ? 30 : null, $status);
    }

    public static function connection(string $provider, string $message): self
    {
        return new self($provider, mb_substr($message, 0, 300), 'connection_error', true, 10);
    }
}

<?php

namespace App\Bridge\Contracts;

use App\Bridge\Support\DownloadedFile;

interface TelegramGateway
{
    /** @return array Telegram Message object */
    public function sendMessage(int|string $chatId, string $text, ?int $replyTo = null): array;

    /** @param string $kind photo|video|voice|audio|document|sticker */
    public function sendMedia(int|string $chatId, string $kind, DownloadedFile $file, ?string $caption = null, ?int $replyTo = null): array;

    public function sendLocation(int|string $chatId, float $lat, float $lng, ?string $title = null, ?string $address = null, ?int $replyTo = null): array;

    public function getChat(int|string $chatId): array;

    /** Calls getMe with an arbitrary token (used once for optional token-based ownership proof; never stored). */
    public function getMeWithToken(string $token): array;

    public function downloadFile(string $fileId): DownloadedFile;

    public function setWebhook(string $url, string $secret): array;

    public function getWebhookInfo(): array;
}

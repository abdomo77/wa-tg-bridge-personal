<?php

namespace App\Bridge\Contracts;

use App\Bridge\Support\DownloadedFile;

interface WhatsAppGateway
{
    /** @return string provider message id (wamid) */
    public function sendText(string $to, string $body, ?string $contextMessageId = null): string;

    /** @param string $type image|video|audio|document|sticker */
    public function sendMedia(string $to, string $type, string $mediaId, ?string $caption = null, ?string $filename = null, ?string $contextMessageId = null): string;

    public function sendLocation(string $to, float $lat, float $lng, ?string $name = null, ?string $address = null, ?string $contextMessageId = null): string;

    /**
     * Reacts to $messageId in the chat with $to; an empty $emoji removes the reaction.
     * $fromMe: the target message was sent by the bridge (a bot reply), not by the user.
     */
    public function sendReaction(string $to, string $messageId, string $emoji, bool $fromMe = false): void;

    public function sendTemplate(string $to, string $name, string $language, array $bodyParams = []): string;

    public function uploadMedia(DownloadedFile $file, string $mime): string;

    public function downloadMedia(string $mediaId): DownloadedFile;

    /** Best effort: shows "typing…" to $to while their bot works on a reply. Drivers without it do nothing. */
    public function typing(string $to): void;
}

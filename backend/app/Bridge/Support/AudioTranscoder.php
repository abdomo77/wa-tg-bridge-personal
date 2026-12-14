<?php

namespace App\Bridge\Support;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Converts audio to Ogg Opus with ffmpeg, the only format WhatsApp plays as a voice note
 * (e.g. Slack agents send Ogg Vorbis). Returns null when ffmpeg is missing or fails: callers fall back.
 */
class AudioTranscoder
{
    public static function isOggOpus(DownloadedFile $file): bool
    {
        $h = @fopen($file->absolutePath(), 'r');
        $head = $h ? (string) fread($h, 128) : '';
        $h && fclose($h);

        return str_starts_with($head, 'OggS') && str_contains($head, 'OpusHead');
    }

    public function toOggOpus(DownloadedFile $file): ?DownloadedFile
    {
        $path = 'bridge-tmp/'.Str::uuid()->toString().'.ogg';
        $out = Storage::disk($file->disk)->path($path);
        $result = Process::timeout(120)->run([
            (string) config('bridge.ffmpeg_path', 'ffmpeg'), '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
            '-i', $file->absolutePath(), '-vn', '-map_metadata', '-1',
            '-c:a', 'libopus', '-b:a', '32k', '-ac', '1', '-ar', '48000', '-application', 'voip', '-f', 'ogg', $out,
        ]);
        $converted = new DownloadedFile($file->disk, $path, 'audio/ogg', (int) (@filesize($out) ?: 0),
            preg_replace('/\.[^.]+$/', '', $file->filename ?: 'voice').'.ogg');
        if ($result->failed() || $converted->size === 0 || ! self::isOggOpus($converted)) {
            Log::warning('bridge.audio_transcode_failed', ['exit' => $result->exitCode(), 'error' => mb_substr($result->errorOutput(), 0, 300)]);
            $converted->delete();

            return null;
        }

        return $converted;
    }
}

<?php

namespace App\Console\Commands;

use App\Models\MediaAttachment;
use App\Models\MessageEvent;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Models\WhatsappIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PruneBridgeData extends Command
{
    protected $signature = 'bridge:prune';

    protected $description = 'Apply data-retention policies: message logs, webhook ids, temporary media, failed jobs, expired codes';

    public function handle(): int
    {
        // Per-user message retention.
        $deleted = 0;
        User::query()->select(['id', 'retention_days'])->chunkById(500, function ($users) use (&$deleted) {
            foreach ($users as $u) {
                $deleted += MessageEvent::query()->where('user_id', $u->id)
                    ->where('created_at', '<', now()->subDays(max(1, (int) $u->retention_days)))
                    ->whereNotIn('status', ['queued', 'held'])->delete();
            }
        });

        $webhooks = WebhookEvent::query()->where('created_at', '<', now()->subDays(config('bridge.retention.webhook_events_days')))->delete();

        // Temporary media that a crashed worker may have left behind.
        $disk = Storage::disk(config('bridge.media_disk'));
        $cutoff = now()->subMinutes(config('bridge.retention.temp_media_minutes'))->timestamp;
        $files = 0;
        foreach ($disk->files('bridge-tmp') as $file) {
            if ($disk->lastModified($file) < $cutoff) {
                $disk->delete($file);
                $files++;
            }
        }
        // signal-cli keeps a copy of every attachment the owner's Signal account receives (friends, groups):
        // the bridge has fetched its destination's long before, so old files are deleted.
        $signalFiles = $this->pruneSignalAttachments();
        MediaAttachment::query()->whereNull('purged_at')->where('expires_at', '<', now())->update(['purged_at' => now(), 'path' => null]);

        WhatsappIdentity::query()->whereNull('verified_at')->where('code_expires_at', '<', now()->subDay())->delete();
        DB::table('failed_jobs')->where('failed_at', '<', now()->subDays(7))->delete();

        $this->info("Pruned {$deleted} message events, {$webhooks} webhook ids, {$files} temp files, {$signalFiles} Signal attachments.");

        return self::SUCCESS;
    }

    private function pruneSignalAttachments(): int
    {
        $dir = rtrim((string) config('bridge.signal.data_dir'), '/').'/attachments';
        if (! is_dir($dir)) {
            return 0;
        }
        $cutoff = now()->subHours(max(1, (int) config('bridge.signal.attachment_ttl_hours')))->timestamp;
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getMTime() < $cutoff && @unlink($file->getPathname())) {
                $count++;
            }
        }

        return $count;
    }
}

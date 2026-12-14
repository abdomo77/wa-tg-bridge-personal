<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class Welcome extends Command
{
    protected $signature = 'bridge:welcome {--check} {--telegram}';

    protected $description = 'Prepare local credentials for the Docker installation';

    public function handle(): int
    {
        $file = '/state/service.env';
        if (! is_writable('/state') || ! config('bridge.whatsapp.baileys_secret')) {
            $this->error('Run this command using the Docker launcher.');

            return self::FAILURE;
        }
        if ($this->option('check')) {
            return User::query()->exists() && is_file($file) ? self::SUCCESS : self::FAILURE;
        }

        if (! User::query()->exists()) {
            $this->info('Create your private login • أنشئ حسابك بكلمة مرور من 12 حرفًا على الأقل');
            while ($this->call('bridge:owner') !== self::SUCCESS) {
                $this->warn('Please try again • حاول مرة أخرى');
            }
        }

        if (! is_file($file) || $this->option('telegram')) {
            $telegram = $this->option('telegram') || $this->choice(
                'Destination • الوجهة (Slack needs a public HTTPS URL)',
                ['Telegram + optional Slack', 'Slack only'],
                0,
            ) !== 'Slack only';
            $id = $hash = '';
            if ($telegram) {
                $this->line('https://my.telegram.org → API development tools');
                $this->line('Enter your Telegram app credentials • أدخل بيانات تطبيق تيليجرام');
                do {
                    $id = trim((string) $this->ask('API ID (numbers only)'));
                } while (! preg_match('/^[1-9][0-9]{0,9}$/D', $id));
                do {
                    $hash = trim((string) $this->secret('API hash (32 hexadecimal characters)', false));
                } while (! preg_match('/^[a-f0-9]{32}$/iD', $hash));

            } else {
                $this->info('Open Connections → Slack after login • افتح الاتصالات واربط حساب Slack بعد الدخول');
            }

            $config = strtr(file_get_contents(base_path('../baileys-service/.env.example')), [
                'BAILEYS_SECRET=' => 'BAILEYS_SECRET='.config('bridge.whatsapp.baileys_secret'),
                'TG_API_ID=' => 'TG_API_ID='.$id,
                'TG_API_HASH=' => 'TG_API_HASH='.$hash,
            ]);
            if (file_put_contents($file.'.tmp', $config) !== strlen($config) || ! rename($file.'.tmp', $file)) {
                $this->error('Could not save settings.');

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}

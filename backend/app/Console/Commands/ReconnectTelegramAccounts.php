<?php

namespace App\Console\Commands;

use App\Bridge\Services\TelegramAccountManager;
use Illuminate\Console\Command;

class ReconnectTelegramAccounts extends Command
{
    protected $signature = 'bridge:telegram-reconnect';

    protected $description = "Hand every linked Telegram account's session back to baileys-service (after it restarted)";

    public function handle(TelegramAccountManager $accounts): int
    {
        $this->info('Reconnected '.$accounts->reconnectAll().' Telegram account(s).');

        return self::SUCCESS;
    }
}

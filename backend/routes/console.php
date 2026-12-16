<?php

use App\Bridge\Support\Destinations;
use Illuminate\Support\Facades\Schedule;

Schedule::command('bridge:prune')->hourly()->withoutOverlapping()->onOneServer();
Schedule::command('bridge:health-check')->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
// Safety net next to baileys-service's "boot" push: sessions it lost are handed back within minutes.
Schedule::command('bridge:telegram-reconnect')->everyFiveMinutes()->withoutOverlapping()->onOneServer()
    ->when(fn () => Destinations::enabled('telegram') && Destinations::telegramMode() === 'account');
Schedule::command('queue:prune-batches')->daily();
// Signal: accounts linked in signal-cli that the bridge does not know (a QR scanned too late) are removed.
Schedule::command('bridge:signal-sweep')->everyTenMinutes()->withoutOverlapping()->onOneServer()
    ->when(fn () => Destinations::enabled('signal'));

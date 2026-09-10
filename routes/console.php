<?php

declare(strict_types=1);

use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// The outbox is only as good as the relay that drains it. Every minute, on the
// events queue — never on the payments queue, which must stay free.
Schedule::call(fn () => app(RelayOutbox::class)->handle())
    ->everyMinute()
    ->name('ventpay:outbox-relay')
    // A short expiry: a relay killed mid-run must not hold the mutex — and so
    // stop every delivery — for hours. Two overlapping relays are safe anyway,
    // because each event is claimed with a conditional update before dispatch.
    ->withoutOverlapping(5);

// The kernel's working data has a retention period, and this is what ends it.
// On the owner connection: the application role has no DELETE on these tables,
// and it should not get one just to enable a prune.
Schedule::command('ventpay:prune-kernel')->dailyAt('03:20')->name('ventpay:prune-kernel');

// The reporting copy of the balances. Fifteen minutes is a deliberate choice:
// the authoritative answer is always a sum over the journal (Ledger::balance),
// and this snapshot exists so a report does not pay for that sum — it carries
// its own refreshed_at, so a reader can see the age instead of assuming none.
Schedule::command('ventpay:refresh-ledger-balances')
    ->everyFifteenMinutes()
    ->name('ventpay:ledger-balances')
    // Concurrently or not, two overlapping refreshes are pure waste: the
    // second would wait for the first and then rebuild the same rows.
    ->withoutOverlapping(30);

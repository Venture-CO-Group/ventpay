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
    ->withoutOverlapping();

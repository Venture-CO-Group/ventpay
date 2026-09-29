<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * M6 ventMail activation review: `mail_dispatches` gets its own retention,
 * scheduled — the same pattern `FailedJobPruneScheduleTest` covers for
 * `failed_jobs`. `VentpayPruneMailDispatchesCommandTest` covers the command
 * itself; this covers only that it is actually scheduled.
 */
function prune_mail_dispatches_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'ventpay:prune-mail-dispatches')) {
            return $event;
        }
    }

    throw new RuntimeException('A ventpay:prune-mail-dispatches nincs ütemezve.');
}

it('a ventpay:prune-mail-dispatches ütemezve van', function () {
    expect(prune_mail_dispatches_event())->not->toBeNull();
});

it('a megőrzési idő konfigurálható, alapértéke 30 nap', function () {
    expect((int) config('ventpay.retention.mail_dispatches_days'))->toBe(30);
});

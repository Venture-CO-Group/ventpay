<?php

declare(strict_types=1);

use App\Console\Commands\VentpayRunOwnerMaintenanceCommand;
use Illuminate\Console\Scheduling\Schedule;

/**
 * M6 ventMail activation review: `mail_dispatches` gets its own retention,
 * scheduled — the same pattern `FailedJobPruneScheduleTest` covers for
 * `failed_jobs`. `VentpayPruneMailDispatchesCommandTest` covers the command
 * itself; this covers only that it is actually scheduled.
 */
it('a ventpay:prune-mail-dispatches az owner-karbantartás lépése, és NINCS az ütemezőben (az owner-jelszó csak az ops konténerben van, HUMAN-QUEUE #174)', function () {
    $scheduled = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains($event->command ?? '', 'ventpay:prune-mail-dispatches'));

    expect(VentpayRunOwnerMaintenanceCommand::DAILY)->toContain('ventpay:prune-mail-dispatches')
        ->and($scheduled)->toHaveCount(0);
});

it('a megőrzési idő konfigurálható, alapértéke 30 nap', function () {
    expect((int) config('ventpay.retention.mail_dispatches_days'))->toBe(30);
});

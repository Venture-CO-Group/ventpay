<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * HUMAN-QUEUE #81 (a): `failed_jobs` gets its own retention, scheduled.
 * Configurable through `ventpay.retention.failed_jobs_days`
 * (`VENTPAY_FAILED_JOBS_RETENTION_DAYS`), the same pattern every other
 * retention setting in `config/ventpay.php` follows.
 *
 * `ventpay:prune-failed-jobs`, not Laravel's own `queue:prune-failed`
 * (PR #91 review S4): the stock command resolves its connection from
 * `config('queue.failed.database')` — the application role, which has
 * neither SELECT/INSERT (until this PR's grant) nor DELETE on
 * `failed_jobs`. `VentpayPruneFailedJobsCommandTest` covers the command
 * itself; this covers only that it is actually scheduled.
 */
function prune_failed_jobs_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'ventpay:prune-failed-jobs')) {
            return $event;
        }
    }

    throw new RuntimeException('A ventpay:prune-failed-jobs nincs ütemezve.');
}

it('a ventpay:prune-failed-jobs ütemezve van', function () {
    expect(prune_failed_jobs_event())->not->toBeNull();
});

it('a megőrzési idő konfigurálható, alapértéke 30 nap', function () {
    expect((int) config('ventpay.retention.failed_jobs_days'))->toBe(30);
});

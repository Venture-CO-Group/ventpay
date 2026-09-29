<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * HUMAN-QUEUE #81 (a): `failed_jobs` gets its own retention, scheduled —
 * Laravel's own `queue:prune-failed` default (24 hours) is not a decision
 * this repo made, and an unscheduled command is a table that grows forever.
 * Configurable through `ventpay.retention.failed_jobs_days`
 * (`VENTPAY_FAILED_JOBS_RETENTION_DAYS`), the same pattern every other
 * retention setting in `config/ventpay.php` follows.
 */
function prune_failed_jobs_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'queue:prune-failed')) {
            return $event;
        }
    }

    throw new RuntimeException('A queue:prune-failed nincs ütemezve.');
}

it('a queue:prune-failed ütemezve van, a konfigurált megőrzési idővel', function () {
    $days = (int) config('ventpay.retention.failed_jobs_days');

    expect($days)->toBeGreaterThan(0);

    $event = prune_failed_jobs_event();

    expect($event->command)->toContain('--hours='.($days * 24));
});

it('a megőrzési idő konfigurálható, alapértéke 30 nap', function () {
    expect((int) config('ventpay.retention.failed_jobs_days'))->toBe(30);
});

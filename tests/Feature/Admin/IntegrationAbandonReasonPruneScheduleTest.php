<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * Owner decision, 2026-10-01: scheduled, the same pattern
 * `MailDispatchPruneScheduleTest` covers for `mail_dispatches`.
 * `VentpayPruneIntegrationAbandonReasonsCommandTest` covers the command
 * itself; this covers only that it is actually scheduled.
 */
function prune_integration_abandon_reasons_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'ventpay:prune-integration-abandon-reasons')) {
            return $event;
        }
    }

    throw new RuntimeException('A ventpay:prune-integration-abandon-reasons nincs ütemezve.');
}

it('a ventpay:prune-integration-abandon-reasons ütemezve van', function () {
    expect(prune_integration_abandon_reasons_event())->not->toBeNull();
});

it('a megőrzési idő konfigurálható, alapértéke 730 nap', function () {
    expect((int) config('ventpay.retention.integration_abandon_reason_days'))->toBe(730);
});

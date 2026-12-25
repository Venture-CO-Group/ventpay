<?php

declare(strict_types=1);

use App\Console\Commands\VentpayRunOwnerMaintenanceCommand;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * `ventpay:run-owner-maintenance`: the routine prunes that need the schema
 * owner, run in sequence from `ops` by the host's cron (HUMAN-QUEUE #174).
 * Each step is isolated: one failing step is logged and alarmed and does not
 * stop the others; the exit code says whether any failed.
 */
const OWNER_STEPS = VentpayRunOwnerMaintenanceCommand::DAILY;

function owner_alerts_recorder(): ArrayObject
{
    $raised = new ArrayObject;
    app()->instance(OperatorAlerts::class, new class($raised) implements OperatorAlerts
    {
        public function __construct(private ArrayObject $raised) {}

        public function raise(OperatorAlert $alert): void
        {
            $this->raised[] = $alert;
        }
    });

    return $raised;
}

it('minden rutin owner-prune lefut sorban, siker esetén 0 a kilépési kód', function () {
    expect(OWNER_STEPS)->toBe([
        'ventpay:prune-kernel',
        'ventpay:prune-gateway-events',
        'ventpay:prune-failed-jobs',
        'ventpay:prune-mail-dispatches',
        'ventpay:prune-onboarding-return-urls',
        'ventpay:prune-invoice-previews',
        'ventpay:prune-document-links',
    ]);

    $pending = $this->artisan('ventpay:run-owner-maintenance', ['--dry-run' => true]);

    foreach (OWNER_STEPS as $step) {
        $pending->expectsOutputToContain("Running {$step}");
    }

    $pending->assertSuccessful();
});

it('egy lépés hibája naplózódik és riaszt, a többit nem állítja meg, a kilépési kód nem nulla', function () {
    $raised = owner_alerts_recorder();
    Log::spy();
    $ran = [];

    foreach (OWNER_STEPS as $step) {
        Artisan::command($step, function () use ($step, &$ran) {
            $ran[] = $step;

            if ($step === 'ventpay:prune-gateway-events') {
                throw new RuntimeException('SQLSTATE[08006] connection refused, password=hunter2');
            }

            return 0;
        });
    }

    $this->artisan('ventpay:run-owner-maintenance')->assertFailed();

    expect($ran)->toBe(OWNER_STEPS);

    $alerts = collect($raised->getArrayCopy());
    expect($alerts)->toHaveCount(1)
        ->and($alerts[0]->kind)->toBe(OperatorAlert::SCHEDULED_TASK_FAILED)
        ->and($alerts[0]->name)->toBe('ventpay:prune-gateway-events')
        // The class, never the message: it may carry anything.
        ->and($alerts[0]->reference)->toBe(RuntimeException::class);

    Log::shouldHaveReceived('error')->once();
});

it('a nem nulla kilépési kódú lépés is hibának számít', function () {
    $raised = owner_alerts_recorder();

    foreach (OWNER_STEPS as $step) {
        Artisan::command($step, fn () => $step === 'ventpay:prune-document-links' ? 1 : 0);
    }

    $this->artisan('ventpay:run-owner-maintenance')->assertFailed();

    expect($raised)->toHaveCount(1)->and($raised[0]->name)->toBe('ventpay:prune-document-links');
});

it('a havi tokenösszevonás csak a hónap 3. napján fut', function () {
    $ran = [];
    foreach ([...OWNER_STEPS, 'ventpay:compact-tokens'] as $step) {
        Artisan::command($step, function () use ($step, &$ran) {
            $ran[] = $step;

            return 0;
        });
    }

    $this->travelTo(now()->setDate(2026, 3, 4)->setTime(3, 20));
    $this->artisan('ventpay:run-owner-maintenance')->assertSuccessful();
    expect($ran)->not->toContain('ventpay:compact-tokens');

    $ran = [];
    $this->travelTo(now()->setDate(2026, 3, 3)->setTime(3, 20));
    $this->artisan('ventpay:run-owner-maintenance')->assertSuccessful();
    expect($ran)->toContain('ventpay:compact-tokens');
});

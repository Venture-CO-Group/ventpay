<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The hourly billing cycle (HUMAN-QUEUE #73): raise, decide the tax, finalise,
 * charge once.
 *
 * Tenant by tenant, each inside its own failure boundary, like dunning: one
 * tenant's broken data must not leave every other tenant unbilled for the
 * month.
 */
final class VentpayBillCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:bill {--tenant= : Only this tenant} {--mode= : test or live (default: every world this deployment serves)}';

    protected $description = 'Run the billing cycle: raise due documents, decide their tax, finalise them and make the first charge.';

    public function handle(TenantDirectory $tenants, TenantContext $context, RunBillingCycle $cycle): int
    {
        $only = $this->option('tenant');
        $failed = 0;
        $at = Carbon::now();

        foreach ($tenants->all() as $tenant) {
            foreach ($this->modesToSweep() as $mode) {
                if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                    continue;
                }

                try {
                    $report = $context->runFor($tenant->id, fn (): array => $cycle->handle($at), $mode);

                    $this->line(sprintf(
                        '%s: %d raised, %d tax decided, %d finalised, %d charge(s) started, %d without a payment method, %d never charged and outside the window, %d failed.',
                        $this->inMode($tenant->slug, $mode),
                        $report['raised'],
                        $report['reassessed'],
                        $report['finalized'],
                        $report['charged'],
                        $report['no_method'],
                        $report['outside_window'],
                        $report['failed'],
                    ));

                    if ($report['token_orders_completed'] + $report['token_orders_abandoned'] + $report['token_orders_uncharged'] > 0) {
                        $this->line(sprintf(
                            '%s: token orders — %d completed, %d abandoned, %d issued and not charged (no card with a mandate).',
                            $this->inMode($tenant->slug, $mode),
                            $report['token_orders_completed'],
                            $report['token_orders_abandoned'],
                            $report['token_orders_uncharged'],
                        ));
                    }
                } catch (Throwable $e) {
                    $failed++;

                    $this->error($this->inMode($tenant->slug, $mode).': billing cycle failed ('.$e::class.').');

                    // And into the log: a scheduled command's output goes nowhere,
                    // and a tenant nobody bills for weeks must leave a trace.
                    Log::error('ventPay billing cycle failed for one tenant.', [
                        'tenant_id' => $tenant->id,
                        'exception' => $e::class,
                    ]);
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

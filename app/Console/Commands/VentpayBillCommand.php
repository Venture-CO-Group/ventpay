<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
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
    protected $signature = 'ventpay:bill {--tenant= : Only this tenant}';

    protected $description = 'Run the billing cycle: raise due documents, decide their tax, finalise them and make the first charge.';

    public function handle(TenantDirectory $tenants, TenantContext $context, RunBillingCycle $cycle): int
    {
        $only = $this->option('tenant');
        $failed = 0;
        $at = Carbon::now();

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            try {
                $report = $context->runFor($tenant->id, fn (): array => $cycle->handle($at));

                $this->line(sprintf(
                    '%s: %d raised, %d tax decided, %d finalised, %d charged, %d without a payment method, %d skipped.',
                    $tenant->slug,
                    $report['raised'],
                    $report['reassessed'],
                    $report['finalized'],
                    $report['charged'],
                    $report['no_method'],
                    $report['failed'],
                ));
            } catch (Throwable $e) {
                $failed++;

                $this->error($tenant->slug.': billing cycle failed ('.$e::class.').');
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

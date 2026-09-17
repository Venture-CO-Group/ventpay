<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Dunning\Application\RunDunning;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Throwable;

/**
 * The scheduled pass over everything that has not been paid (specifikáció 15).
 *
 * Tenant by tenant, and each tenant inside its own failure boundary: dunning
 * runs across the whole platform, and one tenant's broken configuration must
 * not stop every other tenant's customers from being asked — silently, on a
 * schedule, which is how a month of lost revenue happens without an alert.
 */
final class VentpayRunDunningCommand extends Command
{
    protected $signature = 'ventpay:run-dunning {--tenant= : Only this tenant}';

    protected $description = 'Attempt the payments that are due for retry, and move unpaid subscriptions down the entitlement ladder.';

    public function handle(TenantDirectory $tenants, TenantContext $context, RunDunning $dunning): int
    {
        $only = $this->option('tenant');
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            try {
                $outcome = $context->runFor($tenant->id, fn (): array => $dunning->handle());

                $this->line(sprintf(
                    '%s: %d attempt(s), %d recovered, %d exhausted, %d subscription(s) moved.',
                    $tenant->slug,
                    $outcome['attempted'],
                    $outcome['recovered'],
                    $outcome['exhausted'],
                    $outcome['moved'],
                ));
            } catch (Throwable $e) {
                $failed++;

                // The class, not the message: a QueryException's message is the
                // statement with its bindings, and this line reaches a log.
                $this->error($tenant->slug.': dunning failed ('.$e::class.').');
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

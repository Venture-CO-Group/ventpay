<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect V4b's daily reconciliation (ADR 0012, risk 4: a Connect event that
 * never arrives). Every merchant payment of OURS from the last
 * `ventpay.connect.reconcile_days` days is read back from the merchant's
 * account by the reference ventPay stored: an unsettled one is settled, and
 * a refund given on the provider's dashboard is mirrored. It never lists the
 * merchant's account: the merchant's own sales outside ventPay are not
 * ventPay's business and are never imported.
 */
final class VentpayReconcileMerchantPaymentsCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:reconcile-merchant-payments
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: every world served)}';

    protected $description = 'Read ventPay\'s own merchant payments back from the merchants\' accounts, in case an event never came.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $since = Carbon::now()->subDays(max(1, (int) Config::get('ventpay.connect.reconcile_days', 30)));
        $totals = ['read' => 0, 'failed' => 0];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->modesToSweep() as $mode) {
                if ($mode->isLive() && Config::get('ventpay.live.connect') !== true) {
                    continue;
                }

                foreach ([MerchantCharges::class, MerchantRefunds::class] as $service) {
                    try {
                        $counts = $context->runFor($tenant->id, fn (): array => app($service)->reconcile($since), $mode);
                    } catch (Throwable $e) {
                        $counts = ['read' => 0, 'failed' => 1];
                        Log::error('The merchant payment reconciliation failed for a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);
                    }

                    $totals['read'] += $counts['read'];
                    $totals['failed'] += $counts['failed'];
                }
            }
        }

        $this->components->info("Merchant payments: {$totals['read']} read back, {$totals['failed']} failed.");

        return $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

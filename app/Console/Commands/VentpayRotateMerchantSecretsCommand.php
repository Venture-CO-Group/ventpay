<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicerKeyStorageUnavailable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * HUMAN-QUEUE #155 (a), ADR 0012 14. (f): re-seal every merchant invoicer key
 * under the current `VENTPAY_MERCHANT_SECRETS_KEY`.
 *
 * A rotation: move the current key into `VENTPAY_MERCHANT_SECRETS_PREVIOUS_KEYS`,
 * set a new current one (`set-secret.sh`), redeploy, run this in the ops
 * container, then empty the previous list. When `@venture/kms` arrives, the
 * move to it is this command with a kms-backed box.
 *
 * Every tenant, both worlds, each bound in turn: under FORCE RLS even the
 * owner sees a tenant's rows only with that tenant bound. A key nothing can
 * open is left as it is and fails the run — never deleted, never overwritten.
 */
final class VentpayRotateMerchantSecretsCommand extends Command
{
    protected $signature = 'ventpay:rotate-merchant-secrets {--tenant= : Only this tenant}';

    protected $description = 'Re-seal every merchant invoicer key under the current merchant secrets key.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $totals = ['resealed' => 0, 'unreadable' => 0, 'failed' => 0];
        /** @var list<string> $unreadable */
        $unreadable = [];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach (Mode::cases() as $mode) {
                try {
                    $counts = $context->runFor($tenant->id, fn (): array => app(MerchantInvoicers::class)->resealKeys(), $mode);
                } catch (InvoicerKeyStorageUnavailable) {
                    $this->components->error('VENTPAY_MERCHANT_SECRETS_KEY is empty: there is nothing to seal under.');

                    return self::FAILURE;
                } catch (Throwable $e) {
                    $totals['failed']++;
                    Log::error('Re-sealing merchant invoicer keys failed for a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);

                    continue;
                }

                $totals['resealed'] += $counts['resealed'];
                $totals['unreadable'] += $counts['unreadable'];

                foreach ($counts['unreadable_merchant_ids'] as $merchantId) {
                    $unreadable[] = "tenant {$tenant->id} {$mode->value} merchant {$merchantId}";
                }
            }
        }

        // Which merchants must be asked for their key again — ids only.
        foreach ($unreadable as $line) {
            $this->components->warn("Unreadable: {$line}");
        }

        $this->components->info("Merchant invoicer keys: {$totals['resealed']} resealed, {$totals['unreadable']} unreadable, {$totals['failed']} failed.");

        return $totals['unreadable'] === 0 && $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

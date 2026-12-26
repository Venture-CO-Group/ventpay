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
 * ADR 0014 (owner decision 2026-12-26; HUMAN-QUEUE #155 (a) withdrawn): moves every merchant agent key from the
 * Encrypter's form (`vpms1.`) to the family KMS. The old form stays until `--clear-legacy`, and that empties it only
 * where the KMS form opens. Every tenant, both worlds, each bound in turn (FORCE RLS). A key nothing can open is
 * left as it is, named by merchant id, and fails the run. It prints ids and counts — never a key.
 */
final class VentpaySecretsMigrateMerchantKeysCommand extends Command
{
    protected $signature = 'ventpay:secrets:migrate-merchant-keys {--tenant= : Only this tenant id} {--clear-legacy : Empty the old form where the KMS form opens}';

    protected $description = 'Seal every merchant invoicer key with the family KMS (ADR 0014).';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $totals = ['migrated' => 0, 'cleared' => 0, 'unreadable' => 0, 'failed' => 0];
        /** @var list<string> $unreadable */
        $unreadable = [];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach (Mode::cases() as $mode) {
                try {
                    $counts = $context->runFor($tenant->id, fn (): array => app(MerchantInvoicers::class)->migrateKeysToKms((bool) $this->option('clear-legacy')), $mode);
                } catch (InvoicerKeyStorageUnavailable) {
                    $this->components->error('The KMS has no usable key ring: there is nothing to seal under.');

                    return self::FAILURE;
                } catch (Throwable $e) {
                    $totals['failed']++;
                    Log::error('Migrating merchant invoicer keys failed for a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);

                    continue;
                }

                $totals['migrated'] += $counts['migrated'];
                $totals['cleared'] += $counts['cleared'];
                $totals['unreadable'] += $counts['unreadable'];

                foreach ($counts['unreadable_merchant_ids'] as $merchantId) {
                    $unreadable[] = "tenant {$tenant->id} {$mode->value} merchant {$merchantId}";
                }
            }
        }

        foreach ($unreadable as $line) {
            $this->components->warn("Unreadable: {$line}");
        }

        $this->components->info("Merchant invoicer keys: {$totals['migrated']} migrated, {$totals['cleared']} old forms cleared, {$totals['unreadable']} unreadable, {$totals['failed']} failed.");

        return $totals['unreadable'] === 0 && $totals['failed'] === 0 ? self::SUCCESS : self::FAILURE;
    }
}

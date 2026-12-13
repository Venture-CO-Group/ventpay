<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect V7b's sweeper (ADR 0012 8.; every five minutes): a merchant document
 * that is due — its retry time came, its claim lapsed, or it is issued but its
 * PDF is not archived yet — gets its turn. Each issue asks the provider first
 * when an earlier attempt may have reached it.
 *
 * The live world only while `PAYMENTS_LIVE` and `CONNECT_LIVE` are on (there is
 * no live merchant payment otherwise); `INVOICING_MERCHANT_LIVE` is checked per
 * document, where a closed switch only postpones.
 */
final class VentpaySweepMerchantInvoicesCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:sweep-merchant-invoices
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: every world served)}';

    protected $description = 'Issue the merchant invoices that are due, retry the ones that failed for a reason that can pass.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $issued = 0;
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->connectModes() as $mode) {
                try {
                    $due = $context->runFor($tenant->id, fn (): array => app(MerchantFiscalIssuance::class)->due(), $mode);
                } catch (Throwable $e) {
                    $failed++;
                    Log::error('The merchant invoice sweeper could not list a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);

                    continue;
                }

                foreach ($due as $id) {
                    try {
                        $context->runFor($tenant->id, fn () => app(MerchantFiscalIssuance::class)->issue($id), $mode);
                        $issued++;
                    } catch (Throwable $e) {
                        // One document's trouble is not the next one's.
                        $failed++;
                        Log::error('The merchant invoice sweeper failed on a document.', ['merchant_fiscal_document_id' => $id, 'exception' => $e::class]);
                    }
                }
            }
        }

        $this->components->info("Merchant invoices: {$issued} processed, {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<Mode> */
    private function connectModes(): array
    {
        return array_values(array_filter(
            $this->modesToSweep(),
            fn (Mode $mode): bool => ! $mode->isLive() || Config::get('ventpay.live.connect') === true,
        ));
    }
}

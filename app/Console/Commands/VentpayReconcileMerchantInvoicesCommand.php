<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Invoicing\Application\IssueMerchantFiscalDocuments;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The reconciliation sweep (v1.35.0, BACKLOG V7b-utó (9), HUMAN-QUEUE #155 (3);
 * hourly): a merchant payment whose money arrived and that has no fiscal
 * document after the grace window lost its `merchant_payment.succeeded` event.
 * It is given its document through the same idempotent opening the event would
 * have made, and the document goes on the `invoicing` queue — the payment's
 * primary document is unique and the issuing key is the document's id, so no
 * second invoice can come of it.
 *
 * Per tenant and world, under each one's row level security; bounded per run
 * (batch and scan limit). A run that stops at a bound leaves its cursor for the
 * next one, so a long window is read in turns rather than its oldest part
 * forever. The log carries ids and counts, never a guest.
 */
final class VentpayReconcileMerchantInvoicesCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:reconcile-merchant-invoices
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: every world served)}';

    protected $description = 'Give succeeded merchant payments that lost their event the fiscal document they call for.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $now = Carbon::now();
        $before = $now->copy()->subMinutes(max(0, (int) Config::get('ventpay.invoicing.merchant.reconcile_grace_minutes', 30)));
        $since = $now->copy()->subDays(max(1, (int) Config::get('ventpay.invoicing.merchant.reconcile_lookback_days', 14)));
        $batch = max(1, (int) Config::get('ventpay.invoicing.merchant.reconcile_batch', 100));
        $opened = 0;
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->connectModes() as $mode) {
                $cursorKey = 'ventpay:reconcile-merchant-invoices:'.$tenant->id.':'.$mode->value;

                try {
                    $from = Cache::get($cursorKey);
                    // A cursor this API did not issue (or an older shape) is not trusted: start over.
                    $from = is_string($from) && KeysetCursor::decode($from) !== null ? $from : null;
                    $result = $context->runFor($tenant->id, function () use ($context, $since, $before, $batch, $from): array {
                        $result = app(MerchantFiscalIssuance::class)->reconcileMissing($since, $before, $batch, $from);
                        IssueMerchantFiscalDocuments::forDocuments($context, $result['opened']);

                        return $result;
                    }, $mode);

                    $result['next_cursor'] === null ? Cache::forget($cursorKey) : Cache::put($cursorKey, $result['next_cursor'], now()->addDay());
                } catch (Throwable $e) {
                    // One tenant's trouble is not the next one's.
                    $failed++;
                    Log::error('The merchant invoice reconciliation failed for a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);

                    continue;
                }

                $opened += count($result['opened']);

                $capped = $result['capped'];
                // A payment that could not be given its document is an alarm; the cursor moved past it anyway.
                $failed += count($result['failed']);

                if ($result['opened'] !== [] || $result['failed'] !== [] || $capped) {
                    // A document opened here is an event that was lost: worth a person's look.
                    Log::warning('Merchant invoice reconciliation: payments without a document were given one, or the run stopped at its bound.', [
                        'tenant_id' => $tenant->id,
                        'mode' => $mode->value,
                        'opened' => count($result['opened']),
                        'scanned' => $result['scanned'],
                        'capped' => $capped,
                        'failed_merchant_payment_ids' => $result['failed'],
                        'merchant_fiscal_document_ids' => $result['opened'],
                    ]);
                }
            }
        }

        $this->components->info("Merchant invoice reconciliation: {$opened} opened, {$failed} failed.");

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

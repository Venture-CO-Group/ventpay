<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect V4b's sweeper (ADR 0012 12.; every fifteen minutes): an off-session
 * charge or a refund ventPay opened that got no answer is asked again WITH ITS
 * OWN KEY while the provider remembers it — the provider answers with what
 * happened the first time, never a second charge. Past that, the charge is a
 * person's question (the run fails, so the scheduler's alert says so) and the
 * refund is decided by the charge's complete refund list.
 *
 * The live world only while both `PAYMENTS_LIVE` and `CONNECT_LIVE` are on:
 * off, nothing of it was written.
 */
final class VentpaySweepMerchantPaymentsCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:sweep-merchant-payments
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: every world served)}';

    protected $description = 'Replay unanswered merchant charges and refunds with their own keys, and open hosted pages that did not open.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $totals = ['replayed' => 0, 'opened' => 0, 'canceled' => 0, 'detached' => 0, 'attention' => 0, 'failed' => 0];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->connectModes() as $mode) {
                try {
                    $charges = $context->runFor($tenant->id, fn (): array => app(MerchantCharges::class)->sweep(), $mode);
                    $refunds = $context->runFor($tenant->id, fn (): array => app(MerchantRefunds::class)->sweep(), $mode);
                    $cards = $context->runFor($tenant->id, fn (): array => app(MerchantPaymentMethods::class)->sweep(), $mode);
                    // V6b: cloned cards whose first charge never succeeded.
                    $cards['detached'] += $context->runFor($tenant->id, fn (): int => app(MerchantPaymentMethods::class)->sweepPending(), $mode);
                } catch (Throwable $e) {
                    $totals['failed']++;
                    Log::error('The merchant payment sweeper failed for a tenant.', ['tenant_id' => $tenant->id, 'mode' => $mode->value, 'exception' => $e::class]);

                    continue;
                }

                $totals['replayed'] += $charges['replayed'] + $refunds['replayed'];
                $totals['opened'] += $charges['opened'];
                $totals['canceled'] += $refunds['canceled'];
                $totals['detached'] += $cards['detached'];
                // A payment newly handed to a person fails this run once —
                // the alert — and is skipped after.
                $totals['attention'] += $charges['attention'] + $cards['attention'];
                $totals['failed'] += $charges['failed'] + $refunds['failed'] + $cards['failed'];
            }
        }

        $this->components->info("Merchant payments: {$totals['replayed']} replayed, {$totals['opened']} page(s) opened, {$totals['canceled']} refund(s) canceled, {$totals['detached']} card(s) detached, {$totals['attention']} for a person, {$totals['failed']} failed.");

        return $totals['failed'] === 0 && $totals['attention'] === 0 ? self::SUCCESS : self::FAILURE;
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

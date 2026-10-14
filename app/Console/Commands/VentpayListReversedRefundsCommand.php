<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Refunds that came back (HUMAN-QUEUE #93 (a)).
 *
 * A refund the provider paid out and then reversed — the card is gone, the
 * bank sent it back — leaves the customer owed the money again. The consumer
 * app hears `payment.refund_reversed` and the ledger reopens 2400; inside,
 * nobody did. This is the operator's list. How the money then goes back
 * (transfer, credit on the next invoice) is an owner decision (#93 (b)), so
 * the list only names: which refund, which payment, how much, since when.
 *
 * Amounts as the provider reported them, minor units and currency — no
 * formatting, no conversion.
 */
final class VentpayListReversedRefundsCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:list-reversed-refunds
        {--tenant= : Only this tenant}
        {--mode= : test or live (default: both worlds)}';

    protected $description = 'List refunds that the provider paid out and then reversed: the customer is owed that money again.';

    public function handle(TenantDirectory $tenants, TenantContext $context): int
    {
        $only = $this->option('tenant');
        $rows = [];

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($this->modesToDrain() as $mode) {
                try {
                    $found = $context->runFor($tenant->id, fn () => DB::table('refunds')
                        ->whereNotNull('reversed_at')
                        ->orderByDesc('reversed_at')
                        ->get(['id', 'payment_id', 'amount_minor', 'currency', 'reversed_at']), $mode);
                } catch (Throwable $e) {
                    // One tenant's trouble does not hide every other's list.
                    $this->error($this->inMode($tenant->slug, $mode).': could not be read ('.$e::class.').');

                    continue;
                }

                foreach ($found as $refund) {
                    $rows[] = [
                        $this->inMode($tenant->slug, $mode),
                        (string) $refund->id,
                        (string) $refund->payment_id,
                        (string) (int) $refund->amount_minor,
                        (string) $refund->currency,
                        Carbon::parse((string) $refund->reversed_at)->toIso8601String(),
                    ];
                }
            }
        }

        if ($rows === []) {
            $this->info('No reversed refunds.');

            return self::SUCCESS;
        }

        $this->table(['tenant', 'refund', 'payment', 'amount_minor', 'currency', 'reversed_at'], $rows);
        $this->warn(count($rows).' reversed refund(s): each customer is owed that amount again (HUMAN-QUEUE #93 (b) decides how it is paid).');

        return self::SUCCESS;
    }
}

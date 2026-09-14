<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The read model reconciliation asks for: what actually moved, with a sign.
 *
 * Three tables become one list, and the sign is the part that only this module
 * can supply. A refund and a lost dispute move money the other way; summed as
 * absolute values, a month disagrees with the provider by exactly twice the
 * refunds — which looks like a systematic provider error rather than our
 * arithmetic, and that is the kind of difference somebody spends a day on.
 *
 * Only settled rows. A payment waiting on a 3DS challenge has moved nothing,
 * and counting it would make every open challenge a difference.
 */
final readonly class DatabaseSettledMovements implements SettledMovements
{
    public function __construct(
        private DatabaseManager $database,
        private Currencies $currencies,
    ) {}

    public function between(Carbon $from, Carbon $until, Currency $currency): array
    {
        return [
            ...$this->payments($from, $until, $currency),
            ...$this->refunds($from, $until, $currency),
            ...$this->disputes($from, $until, $currency),
        ];
    }

    public function currenciesUsed(): array
    {
        $codes = $this->table('payments')
            ->whereNotNull('settled_at')
            ->distinct()
            ->orderBy('currency')
            ->pluck('currency')
            ->all();

        return array_values(array_map(
            fn (mixed $code): Currency => $this->currencies->get((string) $code),
            $codes,
        ));
    }

    /**
     * @return list<SettledMovement>
     */
    private function payments(Carbon $from, Carbon $until, Currency $currency): array
    {
        return $this->table('payments')
            ->where('state', PaymentState::Succeeded->value)
            ->where('currency', $currency->code)
            ->whereNotNull('gateway_reference')
            ->where('settled_at', '>=', $from)
            ->where('settled_at', '<', $until)
            ->get()
            ->map(fn (object $row): SettledMovement => new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::Charge,
                amount: Money::of((int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->settled_at),
            ))
            ->all();
    }

    /**
     * @return list<SettledMovement>
     */
    private function refunds(Carbon $from, Carbon $until, Currency $currency): array
    {
        return $this->table('refunds')
            ->where('state', PaymentState::Succeeded->value)
            ->where('currency', $currency->code)
            ->whereNotNull('gateway_reference')
            ->where('refunded_at', '>=', $from)
            ->where('refunded_at', '<', $until)
            ->get()
            ->map(fn (object $row): SettledMovement => new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::Refund,
                // Negative, because the money went the other way. This is the
                // sign the whole read model exists to supply.
                amount: Money::of(-(int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->refunded_at),
            ))
            ->all();
    }

    /**
     * @return list<SettledMovement>
     */
    private function disputes(Carbon $from, Carbon $until, Currency $currency): array
    {
        // Only the lost ones. A dispute under review withholds money without
        // moving it, and a won one gives it back — neither is a movement on
        // the provider's books in this window.
        return $this->table('disputes')
            ->where('state', DisputeState::Lost->value)
            ->where('currency', $currency->code)
            // `resolved_at`, not `updated_at`. A movement's date is when the
            // money moved, not when we last wrote the row: a dispute lost in
            // March whose row is touched in April — a redelivered
            // `charge.dispute.closed`, any later write — would drop out of
            // March and appear in April, so March reports a missing event and
            // April an unknown transaction for the same money, possibly into a
            // month that is already closed.
            ->whereNotNull('resolved_at')
            ->where('resolved_at', '>=', $from)
            ->where('resolved_at', '<', $until)
            ->get()
            ->map(fn (object $row): SettledMovement => new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::Dispute,
                amount: Money::of(-(int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->resolved_at),
            ))
            ->all();
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

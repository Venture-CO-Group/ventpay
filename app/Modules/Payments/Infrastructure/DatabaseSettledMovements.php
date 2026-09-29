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
        $movements = $this->table('refunds')
            // Succeeded, OR went out and came back (HUMAN-QUEUE #37): the
            // money left on `refunded_at` either way, and the provider's
            // ledger keeps that movement after the refund fails.
            ->where(fn (Builder $query) => $query
                ->where('state', PaymentState::Succeeded->value)
                ->orWhereNotNull('reversed_at'))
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

        // And back: a separate movement on its own day, as the provider books
        // its `refund_failure` — netted, a refund in one month reversed in the
        // next would vanish from both.
        foreach (
            $this->table('refunds')
                ->where('currency', $currency->code)
                ->whereNotNull('gateway_reference')
                ->whereNotNull('reversed_at')
                ->where('reversed_at', '>=', $from)
                ->where('reversed_at', '<', $until)
                ->get() as $row
        ) {
            $movements[] = new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::RefundReversal,
                amount: Money::of((int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->reversed_at),
            );
        }

        return $movements;
    }

    /**
     * Two movements, not one, and neither is where the state says.
     *
     * The provider takes the money when a dispute is *opened* — a negative
     * adjustment on its books that day — and gives it back when the dispute is
     * *won*. Losing one moves nothing: the money left weeks earlier.
     *
     * Read off `state = lost` and dated by `resolved_at`, as this did, every
     * disputed payment produced three false findings: a missing event on the
     * day it opened (the provider moved money, we showed nothing), an unknown
     * transaction on the day it was lost (we showed a movement, the provider
     * had none), and for a won dispute a missing event for the return, because
     * a won dispute never entered the read model at all.
     *
     * @return list<SettledMovement>
     */
    private function disputes(Carbon $from, Carbon $until, Currency $currency): array
    {
        $movements = [];

        // Opened: the money goes, whatever the dispute later becomes.
        foreach (
            $this->table('disputes')
                ->where('currency', $currency->code)
                // The provider's moment, like the reversal. This is the leg
                // that always exists — every dispute is opened, only a won one
                // is reversed — so a mixed column here is the commoner bug.
                ->whereNotNull('provider_opened_at')
                ->where('provider_opened_at', '>=', $from)
                ->where('provider_opened_at', '<', $until)
                ->get() as $row
        ) {
            $movements[] = new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::Dispute,
                amount: Money::of(-(int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->provider_opened_at),
            );
        }

        // Won: it comes back. A separate movement, on its own day, because
        // that is how the provider books it — and because netting the two
        // would make a dispute opened in one month and won in the next vanish
        // from both.
        foreach (
            $this->table('disputes')
                ->where('state', DisputeState::Won->value)
                ->where('currency', $currency->code)
                // The provider's moment, not ours. A won dispute we were never
                // told the date of is not a movement yet — better an obviously
                // incomplete row than a confident wrong one in the wrong month.
                ->whereNotNull('provider_resolved_at')
                ->where('provider_resolved_at', '>=', $from)
                ->where('provider_resolved_at', '<', $until)
                ->get() as $row
        ) {
            $movements[] = new SettledMovement(
                gatewayReference: (string) $row->gateway_reference,
                type: BalanceTransactionType::DisputeReversal,
                amount: Money::of((int) $row->amount_minor, $currency),
                occurredAt: Carbon::parse((string) $row->provider_resolved_at),
            );
        }

        return $movements;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

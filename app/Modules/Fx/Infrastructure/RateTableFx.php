<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\StoredRate;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * Conversion from the stored quotations, and nothing else (specifikáció 7).
 *
 * Three rules hold here and only here.
 *
 * A rate is never invented. No interpolation between two days, no quotation
 * from after the day asked for, no "near enough" when the newest is older than
 * the threshold — past it the answer is a refusal, because a document issued
 * on a rate nobody published states a forint figure to a tax authority.
 *
 * Every result carries the id of the quotation it used, so an amount can be
 * reconstructed afterwards: which day, which multiplier.
 *
 * And an amount is rounded once in its life. A conversion between two foreign
 * currencies computes in one expression rather than converting through the
 * book currency twice — two roundings of the same amount are a different
 * number, and the difference turns up in a reconciliation as a difference
 * nobody can explain.
 */
final readonly class RateTableFx implements Fx
{
    public function __construct(
        private FxRates $rates,
        private Outbox $outbox,
    ) {}

    public function convert(Money $amount, Currency $into, string $onDate): FxConversion
    {
        $this->assertDate($onDate);

        if ($amount->currency->code === $into->code) {
            // Nothing is consulted and nothing is recorded. A rate id here
            // would name a quotation this conversion did not use, and a
            // "multiply by one" path would be a lie with a citation on it.
            return new FxConversion($amount, null, $onDate);
        }

        $from = $this->rateFor($amount->currency, $onDate);
        $to = $this->rateFor($into, $onDate);

        $stale = $this->isStale($from, $onDate) || $this->isStale($to, $onDate);

        // amount × (rateFrom / unitFrom) ÷ (rateTo / unitTo), with the minor
        // unit exponents folded in — one expression, one rounding. The scales
        // of the two rates cancel through the multiplier and the divisor
        // rather than by rounding either of them first.
        [$fromRate, $fromScale] = $this->scaled($from->rate);
        [$toRate, $toScale] = $this->scaled($to->rate);

        $converted = Rounding::halfUp(
            $amount->amountMinor,
            $fromRate * $toScale * $to->unit * (10 ** $into->exponent),
            $toRate * $fromScale * $from->unit * (10 ** $amount->currency->exponent),
        );

        if ($stale) {
            $this->announceStale($amount->currency->code, $into->code, $from, $to, $onDate);
        }

        return new FxConversion(
            amount: Money::of($converted, $into),
            rateId: $from->currency === $this->ledgerCurrency() ? $to->id : $from->id,
            // The quotation's own day, not the day asked for: whoever reads
            // this back has to be able to see which day's rate was applied.
            quoteDate: $this->olderOf($from, $to),
            stale: $stale,
        );
    }

    /**
     * The quotation that applies, or a refusal.
     *
     * The book currency has none and needs none: it is the pivot, quoted
     * against itself at one. Stored as a row it would be a rate somebody could
     * get wrong.
     */
    private function rateFor(Currency $currency, string $onDate): StoredRate
    {
        if ($currency->code === $this->ledgerCurrency()) {
            return new StoredRate(
                id: 'ledger-currency',
                currency: $currency->code,
                unit: 1,
                rate: '1',
                quoteDate: $onDate,
                source: 'ledger',
            );
        }

        $rate = $this->rates->applicableOn($currency->code, $onDate);

        if ($rate === null) {
            throw FxRateTooOld::for($currency->code, 'never', $onDate, $this->threshold());
        }

        $age = Carbon::parse($rate->quoteDate)->diffInDays(Carbon::parse($onDate));

        if ($age > $this->threshold()) {
            throw FxRateTooOld::for($currency->code, $rate->quoteDate, $onDate, $this->threshold());
        }

        return $rate;
    }

    private function isStale(StoredRate $rate, string $onDate): bool
    {
        return $rate->source !== 'ledger' && $rate->quoteDate !== $onDate;
    }

    private function olderOf(StoredRate $from, StoredRate $to): string
    {
        return $from->quoteDate <= $to->quoteDate ? $from->quoteDate : $to->quoteDate;
    }

    /**
     * A decimal string as an integer and the power of ten it was scaled by.
     *
     * `'402.37'` becomes `[40237, 100]`. Both go into the one rounding below,
     * so the rate's decimals never round anything on their own.
     *
     * @return array{0: int, 1: int}
     */
    private function scaled(string $rate): array
    {
        if (preg_match('/^\d+(\.\d+)?$/', $rate) !== 1) {
            throw new InvalidArgumentException("'{$rate}' is not a decimal rate.");
        }

        $decimals = str_contains($rate, '.') ? strlen(explode('.', $rate)[1]) : 0;
        $digits = str_replace('.', '', $rate);

        return [(int) $digits, 10 ** $decimals];
    }

    private function announceStale(string $from, string $into, StoredRate $a, StoredRate $b, string $onDate): void
    {
        // Once per currency pair and day. Raised on every conversion it would
        // be one alarm per invoice line, which is the volume at which an alarm
        // stops being read.
        $this->outbox->recordOnce(
            new OutboxEvent('fx.rate_stale', [
                'from' => $from,
                'into' => $into,
                'asked_for' => $onDate,
                'quote_date' => $this->olderOf($a, $b),
            ]),
            'fx.rate_stale:'.$from.':'.$into.':'.$onDate,
        );
    }

    private function assertDate(string $date): void
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException("'{$date}' is not a Y-m-d date.");
        }
    }

    private function threshold(): int
    {
        return (int) Config::get('ventpay.fx.max_stale_days');
    }

    private function ledgerCurrency(): string
    {
        return (string) Config::get('ventpay.money.ledger_currency');
    }
}

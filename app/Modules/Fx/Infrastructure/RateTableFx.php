<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\AppliedRate;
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
 * Every result carries the quotations it used — all of them, so an amount can
 * be reconstructed afterwards: which day, which multiplier. A cross-currency
 * conversion consults two, and naming only one would be a citation that reads
 * as complete.
 *
 * And an amount is rounded once in its life. A conversion between two foreign
 * currencies computes in one expression rather than converting through the
 * book currency twice — two roundings of the same amount are a different
 * number, and the difference turns up in a reconciliation as a difference
 * nobody can explain.
 */
final readonly class RateTableFx implements Fx
{
    /**
     * The source recorded on the synthetic quotation of the book currency. Not
     * a value any adapter may use: the factory's driver names are what reach
     * the `source` column, and none of them is this.
     */
    private const PIVOT = 'ledger';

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
            return new FxConversion($amount, $onDate);
        }

        $from = $this->rateFor($amount->currency, $onDate);
        $to = $this->rateFor($into, $onDate);

        $stale = $this->isStale($from, $onDate) || $this->isStale($to, $onDate);

        // amount × (rateFrom / unitFrom) ÷ (rateTo / unitTo), with the minor
        // unit exponents folded in — one expression, one rounding. The scales
        // of the two rates cancel through the multiplier and the divisor
        // rather than by rounding either of them first.
        //
        // Assembled in bcmath, not with PHP's `*`. Two six-decimal quotations
        // and a two-digit exponent already multiply out to 4e16; eight
        // decimals reach 4e20, where a native integer silently becomes a
        // float and the factor stops being exact. The stored rate's scale is
        // bounded by a CHECK constraint, but the arithmetic must not depend on
        // that bound holding — the two live in different files.
        [$fromRate, $fromScale] = $this->scaled($from->rate);
        [$toRate, $toScale] = $this->scaled($to->rate);

        $converted = Rounding::halfUpExact(
            (string) $amount->amountMinor,
            $this->product([$fromRate, $toScale, (string) $to->unit, $this->power($into->exponent)]),
            $this->product([$toRate, $fromScale, (string) $from->unit, $this->power($amount->currency->exponent)]),
        );

        if ($stale) {
            $this->announceStale($amount->currency->code, $into->code, $from, $to, $onDate);
        }

        return new FxConversion(
            amount: Money::of($converted, $into),
            askedFor: $onDate,
            // Both quotations, not one. The one that ends up in the divisor is
            // as much a part of the answer as the one in the multiplier, and a
            // citation naming only half of it is a citation that reads as
            // complete.
            rates: array_values(array_filter([$this->applied($from), $this->applied($to)])),
            stale: $stale,
        );
    }

    /**
     * The quotation as evidence, or null for the book currency.
     *
     * The pivot is not a row in `fx_rates` and must not be cited as one: an id
     * that resolves to nothing is worse than an absence, because somebody will
     * try to look it up.
     */
    private function applied(StoredRate $rate): ?AppliedRate
    {
        if ($rate->source === self::PIVOT) {
            return null;
        }

        return new AppliedRate(
            rateId: $rate->id,
            currency: $rate->currency,
            rate: $rate->rate,
            unit: $rate->unit,
            quoteDate: $rate->quoteDate,
        );
    }

    /**
     * @param  list<string>  $factors
     */
    private function product(array $factors): string
    {
        return array_reduce($factors, fn (string $carry, string $factor): string => bcmul($carry, $factor, 0), '1');
    }

    private function power(int $exponent): string
    {
        return bcpow('10', (string) $exponent, 0);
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
                source: self::PIVOT,
            );
        }

        $rate = $this->rates->applicableOn($currency->code, $onDate);

        if ($rate === null) {
            throw FxRateTooOld::for($currency->code, 'never', $onDate, $this->threshold());
        }

        // Never negative. applicableOn() already refuses a quotation from
        // after the day asked for, but this file must not depend on that
        // filter surviving in the other one: a future quotation arriving here
        // with an age of −2 would pass the threshold silently.
        $age = max(0, (int) Carbon::parse($rate->quoteDate)->diffInDays(Carbon::parse($onDate)));

        if ($age > $this->threshold()) {
            throw FxRateTooOld::for($currency->code, $rate->quoteDate, $onDate, $this->threshold());
        }

        return $rate;
    }

    private function isStale(StoredRate $rate, string $onDate): bool
    {
        return $rate->source !== self::PIVOT && $rate->quoteDate !== $onDate;
    }

    private function olderOf(StoredRate $from, StoredRate $to): string
    {
        return $from->quoteDate <= $to->quoteDate ? $from->quoteDate : $to->quoteDate;
    }

    /**
     * A decimal string as an integer and the power of ten it was scaled by.
     *
     * `'402.37'` becomes `['40237', '100']`. Both go into the one rounding
     * above, so the rate's decimals never round anything on their own.
     *
     * Strings, not integers, and that is the point: `(int) '40237000…'` past
     * 19 digits is PHP_INT_MAX with no exception raised, which is a rate
     * quietly replaced by a different one.
     *
     * @return array{0: string, 1: string}
     */
    private function scaled(string $rate): array
    {
        if (preg_match('/^\d+(\.\d+)?$/', $rate) !== 1) {
            throw new InvalidArgumentException("'{$rate}' is not a decimal rate.");
        }

        if (preg_match('/^0+(\.0+)?$/', $rate) === 1) {
            // The column's CHECK already refuses this, and that is not enough:
            // the file's own principle is that the arithmetic must not depend
            // on a constraint that lives in another file. On the divisor's side
            // zero is at least loud; on the multiplier's it is a silent nil.
            throw new InvalidArgumentException('A quotation of zero is not a rate.');
        }

        $decimals = str_contains($rate, '.') ? strlen(explode('.', $rate)[1]) : 0;

        return [str_replace('.', '', $rate), $this->power($decimals)];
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

<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * The run rate at one moment, with everything needed to argue about it.
 *
 * A single number is not a report. "MRR is 4.2 M" invites exactly two
 * questions — what counts, and at what rate — and a dashboard that cannot
 * answer them gets quietly distrusted and then quietly ignored. So the
 * snapshot carries the parts: per currency, what is at risk, what is leaving,
 * what was excluded, and which quotations made it forint.
 */
final readonly class RevenueSnapshot
{
    /**
     * @param  array<string, Money>  $monthly  currency code → monthly run rate
     * @param  array<string, Money>  $annual
     * @param  array<string, Money>  $atRisk  of the monthly rate, the part in dunning
     * @param  array<string, Money>  $ending  of the monthly rate, cancelling at period end
     * @param  list<string>  $unconvertible  currencies with no usable quotation
     * @param  list<string>  $fxRateIds
     */
    public function __construct(
        public string $asOf,
        public array $monthly,
        public array $annual,
        public array $atRisk,
        public array $ending,
        public Money $monthlyHuf,
        public Money $annualHuf,
        public array $unconvertible,
        public array $fxRateIds,
        public ?string $fxQuoteDate,
        public bool $fxStale,
        public int $trialing,
        public int $usageBased,
        /**
         * Charges whose price could not be resolved, or carried no amount.
         * Not usage-based — incomplete, which is a different problem and a
         * different fix.
         */
        public int $unpriced,
        /**
         * True while the ledger is not the authority (specifikáció 14.5). The
         * figures are then computed from the operational tables, which is
         * useful and is not the books; saying so on every response is cheaper
         * than explaining it after a decision was made on one.
         */
        public bool $provisional,
    ) {}

    public function monthlyIn(string $currency): Money
    {
        return $this->monthly[$currency] ?? Money::zero($this->currencyFor($currency));
    }

    public function annualIn(string $currency): Money
    {
        return $this->annual[$currency] ?? Money::zero($this->currencyFor($currency));
    }

    public function atRiskIn(string $currency): Money
    {
        return $this->atRisk[$currency] ?? Money::zero($this->currencyFor($currency));
    }

    public function endingIn(string $currency): Money
    {
        return $this->ending[$currency] ?? Money::zero($this->currencyFor($currency));
    }

    public function monthlyInHuf(): Money
    {
        return $this->monthlyHuf;
    }

    /**
     * The currency of an amount we do not have, for a zero we do.
     *
     * A zero still needs an exponent: `0` in HUF and `0.00` in EUR are the same
     * quantity and different strings, and the reader formats what it is given.
     */
    private function currencyFor(string $code): Currency
    {
        foreach ([$this->monthly, $this->annual] as $amounts) {
            if (array_key_exists($code, $amounts)) {
                return $amounts[$code]->currency;
            }
        }

        // Nothing in this report uses the currency, so its exponent is not on
        // hand. HUF is the one that differs from the two-digit default, and
        // guessing wrong here only ever affects how a zero is written.
        return new Currency($code, $code === 'HUF' ? 0 : 2);
    }
}

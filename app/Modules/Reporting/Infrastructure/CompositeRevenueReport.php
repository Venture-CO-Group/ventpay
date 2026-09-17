<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\MonthlyRecurringRevenue;
use App\Modules\Reporting\Domain\RevenueSnapshot;
use App\Modules\Reporting\Domain\UnreportableCharge;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The run rate, composed from the modules that own the facts.
 *
 * Nothing here reads another module's tables: the subscriptions module says
 * which charges carry money, the catalogue says what they cost, the Fx module
 * says what that is in forint, and the ledger says whether any of it is
 * authoritative yet. That is four boundaries, and the alternative — four joins
 * in one query — would be faster and would make this file the place where
 * "what counts as revenue" is decided a second time.
 */
final readonly class CompositeRevenueReport implements RevenueReport
{
    private const BOOK_CURRENCY = 'HUF';

    /**
     * Charges resolved against the catalogue in one go.
     */
    private const BUFFER = 500;

    public function __construct(
        private SubscriptionReportQuery $subscriptions,
        private Catalogue $catalogue,
        private Currencies $currencies,
        private Fx $fx,
        private Ledger $ledger,
    ) {}

    public function asOf(Carbon $moment): RevenueSnapshot
    {
        $monthly = new MonthlyRecurringRevenue;
        $atRisk = new MonthlyRecurringRevenue;
        $ending = new MonthlyRecurringRevenue;
        $usageBased = 0;
        $unpriced = 0;

        // A buffer, not the whole list. The charges arrive as a stream so a
        // large tenant cannot exhaust memory in one request, and the prices
        // are resolved a bufferful at a time — one query per buffer rather
        // than one per charge.
        $buffer = [];

        foreach ($this->subscriptions->recurringCharges() as $charge) {
            $buffer[] = $charge;

            if (count($buffer) >= self::BUFFER) {
                $this->accumulate($buffer, $monthly, $atRisk, $ending, $usageBased, $unpriced);
                $buffer = [];
            }
        }

        $this->accumulate($buffer, $monthly, $atRisk, $ending, $usageBased, $unpriced);

        $huf = $this->currencies->get(self::BOOK_CURRENCY);

        $monthlyTotals = [];
        $annualTotals = [];
        $atRiskTotals = [];
        $endingTotals = [];
        $monthlyHuf = Money::zero($huf);
        $annualHuf = Money::zero($huf);
        $unconvertible = [];
        $rateIds = [];
        $quoteDates = [];
        $stale = false;

        foreach ($monthly->currencies() as $code) {
            $currency = $this->currencies->get($code);

            $monthlyTotals[$code] = $monthly->total($currency);
            $annualTotals[$code] = $monthly->annual($currency);
            $atRiskTotals[$code] = $atRisk->total($currency);
            $endingTotals[$code] = $ending->total($currency);

            if ($code === self::BOOK_CURRENCY) {
                $monthlyHuf = $monthlyHuf->plus($monthlyTotals[$code]);
                $annualHuf = $annualHuf->plus($annualTotals[$code]);

                continue;
            }

            try {
                $month = $this->fx->convert($monthlyTotals[$code], $huf, $moment->toDateString());
                $year = $this->fx->convert($annualTotals[$code], $huf, $moment->toDateString());
            } catch (FxRateTooOld|UnknownFxCurrency) {
                // Named, not dropped. A currency missing from the forint total
                // makes that total quietly smaller than the business, and a
                // quietly smaller number is the one somebody plans against.
                $unconvertible[] = $code;

                continue;
            }

            $monthlyHuf = $monthlyHuf->plus($month->amount);
            $annualHuf = $annualHuf->plus($year->amount);

            // Both conversions, not just the monthly one. They ask the same
            // day and today get the same quotation — but "today they agree" is
            // how an incomplete citation survives review, and a citation that
            // looks complete is worse than none.
            foreach ([$month, $year] as $conversion) {
                $rateIds = array_merge($rateIds, $conversion->rateIds());
                $stale = $stale || $conversion->stale;

                if ($conversion->quoteDate() !== null) {
                    $quoteDates[] = $conversion->quoteDate();
                }
            }
        }

        $counts = $this->subscriptions->countsByState();

        return new RevenueSnapshot(
            asOf: $moment->toIso8601String(),
            monthly: $monthlyTotals,
            annual: $annualTotals,
            atRisk: $atRiskTotals,
            ending: $endingTotals,
            monthlyHuf: $monthlyHuf,
            annualHuf: $annualHuf,
            unconvertible: $unconvertible,
            fxRateIds: array_values(array_unique($rateIds)),
            // The oldest quotation used: a reader asking how current the
            // forint figure is, is asking about the weakest link.
            fxQuoteDate: $quoteDates === [] ? null : min($quoteDates),
            fxStale: $stale,
            trialing: $counts[SubscriptionState::Trialing->value] ?? 0,
            usageBased: $usageBased,
            unpriced: $unpriced,
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }

    /**
     * Fold one buffer of charges into the accumulators.
     *
     * @param  list<RecurringCharge>  $charges
     */
    private function accumulate(
        array $charges,
        MonthlyRecurringRevenue $monthly,
        MonthlyRecurringRevenue $atRisk,
        MonthlyRecurringRevenue $ending,
        int &$usageBased,
        int &$unpriced,
    ): void {
        if ($charges === []) {
            return;
        }

        $prices = $this->catalogue->pricesByIds(array_map(
            fn (RecurringCharge $charge): string => $charge->priceId,
            $charges,
        ));

        foreach ($charges as $charge) {
            $price = $prices[$charge->priceId] ?? null;

            if ($price === null) {
                // The same rule as the unconvertible currencies: what is left
                // out is NAMED. Dropping it would make the run rate quietly
                // smaller than the business, and quietly smaller is the number
                // somebody plans against.
                $unpriced++;

                continue;
            }

            if (! $this->isFixed($price->definition->model)) {
                // A metered or tiered charge has no monthly amount until the
                // month is over. Counting it as zero understates the run rate
                // silently; inventing a figure is worse. It is counted as a
                // subscription instead, so the reader knows the rate does not
                // describe all of them.
                $usageBased++;

                continue;
            }

            $amount = $price->amount;

            if ($amount === null) {
                // A fixed price with no amount is not usage-based, it is
                // incomplete. Counting it under the other heading would say
                // something false about the catalogue.
                $unpriced++;

                continue;
            }

            $line = $amount->times($charge->quantity);

            try {
                $monthly->add($line, $charge->interval, $charge->intervalCount);
            } catch (InvalidArgumentException) {
                // The interval came out of our own table, not out of the
                // request. Left as an InvalidArgumentException it renders as a
                // 400 "invalid-request", and the caller goes looking through
                // their own parameters for a fault that is on this side.
                //
                // Which of the two columns is wrong is stated, because the
                // reader goes and looks at the one the message names.
                throw $charge->intervalCount < 1
                    ? UnreportableCharge::intervalCount($charge->subscriptionId, $charge->intervalCount)
                    : UnreportableCharge::interval($charge->subscriptionId, $charge->interval);
            }

            if ($charge->state === SubscriptionState::PastDue->value) {
                $atRisk->add($line, $charge->interval, $charge->intervalCount);
            }

            if ($charge->cancelAtPeriodEnd) {
                $ending->add($line, $charge->interval, $charge->intervalCount);
            }
        }
    }

    /**
     * Whether a monthly amount can be known before the month happens.
     */
    private function isFixed(PricingModel $model): bool
    {
        return $model === PricingModel::Flat || $model === PricingModel::PerUnit;
    }
}

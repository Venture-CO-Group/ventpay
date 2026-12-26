<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\CustomerAccountReport;
use App\Modules\Reporting\Domain\CustomerAccount\CustomerLicence;
use App\Modules\Reporting\Domain\CustomerAccount\CustomerSpend;
use App\Modules\Reporting\Domain\CustomerAccount\SpendNotConvertible;
use App\Modules\Reporting\Domain\MonthlyRecurringRevenue;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * One customer's licences and spend, composed from the modules that own the
 * facts — as `CompositeRevenueReport` does, and for the same reason: the
 * subscriptions module says what the customer holds, the catalogue's ONE
 * price resolver says what it costs (the country override included), the Fx
 * module says what that is in forint, and the billing module says what was
 * issued. Nothing here reads another module's tables.
 *
 * Every forint figure is rounded at most once in its life: a monthly price
 * converts once; a forint price on another interval is made monthly once; a
 * foreign price on another interval would need both and is left null rather
 * than rounded twice.
 */
final readonly class CompositeCustomerAccountReport implements CustomerAccountReport
{
    private const BOOK_CURRENCY = 'HUF';

    public function __construct(
        private Subscriptions $subscriptions,
        private Catalogue $catalogue,
        private PriceResolver $prices,
        private BillingDocumentBrowse $documents,
        private Currencies $currencies,
        private Tenants $tenants,
        private Fx $fx,
        private Config $config,
    ) {}

    public function licences(string $customerId, Carbon $now): array
    {
        $held = array_values(array_filter(
            $this->subscriptions->forCustomer($customerId),
            fn (SubscriptionRef $subscription): bool => $subscription->state->grantsEntitlement(),
        ));

        $apps = $this->catalogue->productKeysOf(array_map(fn (SubscriptionRef $s): string => $s->planVersionId, $held));
        $today = $now->copy()->setTimezone($this->tenants->timezone())->toDateString();
        $huf = $this->currencies->get(self::BOOK_CURRENCY);

        $licences = [];

        foreach ($held as $subscription) {
            $app = $apps[$subscription->planVersionId] ?? null;

            if ($app === null) {
                continue;
            }

            $seats = $this->subscriptions->quantityOf($subscription->id);
            $line = $this->listedLine($subscription, $seats);
            $included = $line !== null && $line->isZero();

            $licences[] = new CustomerLicence(
                app: $app,
                state: $subscription->state->value,
                seatsTotal: $seats,
                monthlyHuf: $line === null || $included ? null : $this->monthlyHuf($line, $subscription, $huf, $today),
                kind: $included ? CustomerLicence::KIND_INCLUDED : CustomerLicence::KIND_PAID,
                currency: $subscription->currency,
            );
        }

        usort($licences, fn (CustomerLicence $a, CustomerLicence $b): int => [$a->app, $a->state] <=> [$b->app, $b->state]);

        return $licences;
    }

    public function spend(string $customerId, Carbon $now, int $months): CustomerSpend
    {
        $zone = $this->tenants->timezone();
        $first = $now->copy()->setTimezone($zone)->startOfMonth()->subMonthsNoOverflow($months - 1);

        $totals = [];

        for ($i = 0; $i < $months; $i++) {
            $totals[$first->copy()->addMonthsNoOverflow($i)->format('Y-m')] = 0;
        }

        $huf = $this->currencies->get(self::BOOK_CURRENCY);

        foreach ($this->documents->issuedFor($customerId, $first->copy()->utc()) as $document) {
            if ($document->finalizedAt === null) {
                continue;
            }

            $issued = $document->finalizedAt->copy()->setTimezone($zone);
            $month = $issued->format('Y-m');

            if (! array_key_exists($month, $totals)) {
                continue;
            }

            // What was billed, less what was credited back on it.
            $billed = $document->outstanding();

            $totals[$month] += $this->inForint($billed, $huf, $issued->toDateString());
        }

        return new CustomerSpend((string) $this->config->get('ventpay.fx.provider'), $totals);
    }

    /**
     * The subscription's listed charge for one period, or null when it has
     * none known in advance (usage-based or tiered, or no published price).
     */
    private function listedLine(SubscriptionRef $subscription, int $seats): ?Money
    {
        try {
            $price = $this->prices->resolve(
                $subscription->planVersionId,
                $subscription->currency,
                $subscription->billingInterval,
                $subscription->intervalCount,
                $this->subscriptions->priceCountryForChange($subscription->id, $subscription->planVersionId),
                $this->subscriptions->fxPinForChange($subscription->id, $subscription->planVersionId),
            )->price;
        } catch (InvalidArgumentException) {
            return null;
        }

        if (! in_array($price->definition->model, [PricingModel::Flat, PricingModel::PerUnit], true) || $price->amount === null) {
            return null;
        }

        return $price->amount->times($seats);
    }

    private function monthlyHuf(Money $line, SubscriptionRef $subscription, Currency $huf, string $today): ?int
    {
        if ($subscription->billingInterval === 'month' && $subscription->intervalCount === 1) {
            $monthly = $line;
        } elseif ($line->currency->code === self::BOOK_CURRENCY) {
            $rate = new MonthlyRecurringRevenue;

            try {
                $rate->add($line, $subscription->billingInterval, $subscription->intervalCount);
            } catch (InvalidArgumentException) {
                return null;
            }

            $monthly = $rate->total($huf);
        } else {
            return null;
        }

        if ($monthly->currency->code === self::BOOK_CURRENCY) {
            return $monthly->amountMinor;
        }

        try {
            return $this->fx->convert($monthly, $huf, $today)->amount->amountMinor;
        } catch (FxRateTooOld) {
            return null;
        }
    }

    private function inForint(Money $amount, Currency $huf, string $onDate): int
    {
        if ($amount->currency->code === self::BOOK_CURRENCY) {
            return $amount->amountMinor;
        }

        try {
            return $this->fx->convert($amount, $huf, $onDate)->amount->amountMinor;
        } catch (FxRateTooOld) {
            throw SpendNotConvertible::currency($amount->currency->code);
        }
    }
}

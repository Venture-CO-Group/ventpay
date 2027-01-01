<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Contracts;

use App\Modules\Catalog\Domain\PlanRef;
use App\Modules\Catalog\Domain\PlanVersionRef;
use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * What the catalogue offers the rest of the system.
 *
 * Reads are by version id, never by plan id: a running subscription is priced
 * on the version it was signed on, and an interface that only answered "the
 * current price" would make grandfathering impossible to express
 * (specifikáció 8.2).
 */
interface Catalogue
{
    public function createPlan(string $productKey, string $planKey, string $name): PlanRef;

    /**
     * A new draft version of a plan. Numbered from the last one, whether that
     * one was published or not.
     */
    public function draftVersion(string $planId): PlanVersionRef;

    public function addPrice(
        string $planVersionId,
        Currency $currency,
        string $interval,
        PricingModel $model,
        ?Money $amount = null,
        ?PriceDefinition $definition = null,
        int $intervalCount = 1,
        TaxBehavior $taxBehavior = TaxBehavior::Exclusive,
    ): PriceRef;

    /**
     * @param  int|null  $limit  null is unlimited, which is not the same as zero
     */
    public function setFeature(string $planVersionId, string $featureKey, ?int $limit): void;

    /**
     * Freezes the version. From here the rows behind it cannot change, which
     * is what lets a subscription keep pointing at them for years.
     */
    public function publish(string $planVersionId): PlanVersionRef;

    public function currentVersion(string $planId): ?PlanVersionRef;

    /**
     * One version by id, whether published or not.
     *
     * Other modules need to ask "is this version published" without reaching
     * into the catalogue's tables — a subscription may only be sold or moved
     * onto a version whose prices can no longer change.
     */
    public function version(string $planVersionId): PlanVersionRef;

    /**
     * The plan itself — its key is what the outside world calls it.
     *
     * Entitlements answers with a plan name ("pro"), and the alternative was a
     * join from another module into `plans`. The key is catalogue's word for
     * its own thing, so asking for it is the boundary working rather than the
     * boundary being crossed.
     */
    public function plan(string $planId): PlanRef;

    /** A plan by the two keys people write down (`ventmail`, `growth`); null when this tenant has none. */
    public function planByKey(string $productKey, string $planKey): ?PlanRef;

    /**
     * How many of the same product's plans are cheaper than this one: 0 is the
     * smallest. By the monthly EUR price (per unit where the plan is) of each
     * current version — one currency, so any two ranks can be compared. Null
     * when this plan has no such price.
     */
    public function planRank(string $planId): ?int;

    public function priceFor(string $planVersionId, string $currency, string $interval, int $intervalCount = 1): PriceRef;

    /**
     * Several prices at once, keyed by id.
     *
     * For readers that already hold the ids — a report over every subscription
     * item holds thousands — and would otherwise ask one at a time. Missing
     * ids are simply absent from the result rather than throwing: a caller
     * looking up a list wants to know which ones resolved, and one deleted row
     * should not take the whole report down.
     *
     * @param  list<string>  $priceIds
     * @return array<string, PriceRef>
     */
    public function pricesByIds(array $priceIds): array;

    /**
     * The product key of each plan version — the app a subscription is to
     * (`ventdocs`), which is what a customer-facing reader names it by. One
     * query; versions not in this tenant are simply absent.
     *
     * @param  list<string>  $planVersionIds
     * @return array<string, string> plan version id => product key
     */
    public function productKeysOf(array $planVersionIds): array;

    /**
     * @return array<string, int|null> feature key => limit, null meaning unlimited
     */
    public function featuresFor(string $planVersionId): array;
}

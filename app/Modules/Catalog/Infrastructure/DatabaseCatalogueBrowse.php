<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Browse\CouponPage;
use App\Modules\Catalog\Domain\Browse\CouponView;
use App\Modules\Catalog\Domain\Browse\FeatureLimit;
use App\Modules\Catalog\Domain\Browse\PlanDetail;
use App\Modules\Catalog\Domain\Browse\PlanSummary;
use App\Modules\Catalog\Domain\Browse\PlanSummaryPage;
use App\Modules\Catalog\Domain\Browse\PlanVersionView;
use App\Modules\Catalog\Domain\Browse\PriceView;
use App\Modules\Catalog\Domain\Browse\TierView;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Row level security scopes every read here to the bound tenant; the queries
 * name no tenant, as the other browse readers do not.
 */
final class DatabaseCatalogueBrowse implements CatalogueBrowse
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly Currencies $currencies,
    ) {}

    public function plans(?string $cursor = null, int $limit = 25): PlanSummaryPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->summaries()->orderBy('p.created_at')->orderBy('p.id')->limit($limit + 1);

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(p.created_at, p.id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new PlanSummaryPage(
            plans: array_map(fn (object $row): PlanSummary => $this->summary($row), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function plan(string $planId): ?PlanDetail
    {
        if (! Str::isUuid($planId)) {
            return null;
        }

        $row = $this->summaries()->where('p.id', $planId)->first();

        if ($row === null) {
            return null;
        }

        $versions = $this->table('plan_versions')
            ->select(['id', 'version', 'published_at', 'effective_from'])
            ->where('plan_id', $planId)
            ->orderByDesc('version')
            ->get()
            ->all();

        $versionIds = array_map(fn (object $v): string => (string) $v->id, $versions);
        $prices = $this->pricesOf($versionIds);
        $features = $this->featuresOf($versionIds);

        return new PlanDetail(
            plan: $this->summary($row),
            versions: array_map(fn (object $v): PlanVersionView => new PlanVersionView(
                id: (string) $v->id,
                version: (int) $v->version,
                publishedAt: $v->published_at === null ? null : Carbon::parse((string) $v->published_at),
                effectiveFrom: $v->effective_from === null ? null : Carbon::parse((string) $v->effective_from),
                prices: $prices[(string) $v->id] ?? [],
                features: $features[(string) $v->id] ?? [],
            ), $versions),
        );
    }

    public function coupons(?string $cursor = null, int $limit = 25): CouponPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table('coupons as c')
            ->leftJoin('plans as p', 'p.id', '=', 'c.plan_id')
            ->leftJoin('products as pr', 'pr.id', '=', 'p.product_id')
            ->select([
                'c.id', 'c.code', 'c.percent_bp', 'c.amount_minor', 'c.currency', 'c.duration',
                'c.duration_in_periods', 'c.redeem_by', 'c.times_redeemed', 'c.max_redemptions',
                'c.stackable', 'c.active', 'c.created_at', 'p.key as plan_key', 'pr.key as product_key',
            ])
            ->orderBy('c.created_at')
            ->orderBy('c.id')
            ->limit($limit + 1);

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(c.created_at, c.id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new CouponPage(
            coupons: array_map(fn (object $row): CouponView => new CouponView(
                id: (string) $row->id,
                code: (string) $row->code,
                percentage: $row->percent_bp === null ? null : Percentage::ofBasisPoints((int) $row->percent_bp),
                amount: $row->amount_minor === null || $row->currency === null
                    ? null
                    : Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
                duration: CouponDuration::from((string) $row->duration),
                durationInPeriods: $row->duration_in_periods === null ? null : (int) $row->duration_in_periods,
                redeemBy: $row->redeem_by === null ? null : Carbon::parse((string) $row->redeem_by),
                timesRedeemed: (int) $row->times_redeemed,
                maxRedemptions: $row->max_redemptions === null ? null : (int) $row->max_redemptions,
                stackable: (bool) $row->stackable,
                active: (bool) $row->active,
                planKey: $row->plan_key === null ? null : (string) $row->plan_key,
                productKey: $row->product_key === null ? null : (string) $row->product_key,
            ), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    private function summaries(): Builder
    {
        return $this->table('plans as p')
            ->join('products as pr', 'pr.id', '=', 'p.product_id')
            ->select(['p.id', 'p.key', 'p.name', 'p.active', 'p.created_at', 'pr.key as product_key', 'pr.name as product_name'])
            // The same "current" as `Catalogue::currentVersion()`: the last
            // published one.
            ->selectRaw('(select max(v.version) from plan_versions v where v.plan_id = p.id and v.published_at is not null) as current_version')
            // The draft WAITING BEHIND the current one: newer than every
            // published version. An older draft left behind by a later publish
            // would never be sold — `currentVersion()` takes the maximum — and
            // naming it "the draft" would say it is next.
            ->selectRaw('(select max(d.version) from plan_versions d where d.plan_id = p.id and d.published_at is null
                and d.version > coalesce((select max(v.version) from plan_versions v where v.plan_id = p.id and v.published_at is not null), 0)) as draft_version');
    }

    private function summary(object $row): PlanSummary
    {
        return new PlanSummary(
            id: (string) $row->id,
            productKey: (string) $row->product_key,
            productName: (string) $row->product_name,
            planKey: (string) $row->key,
            name: (string) $row->name,
            active: (bool) $row->active,
            currentVersion: $row->current_version === null ? null : (int) $row->current_version,
            draftVersion: $row->draft_version === null ? null : (int) $row->draft_version,
        );
    }

    /**
     * @param  list<string>  $versionIds
     * @return array<string, list<PriceView>>
     */
    private function pricesOf(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $prices = $this->table('prices')
            ->select(['id', 'plan_version_id', 'currency', 'billing_interval', 'interval_count', 'model', 'amount_minor', 'package_size', 'meter_key', 'tax_behavior'])
            ->whereIn('plan_version_id', $versionIds)
            ->orderBy('currency')
            ->orderBy('billing_interval')
            ->orderBy('interval_count')
            ->get()
            ->all();

        $tiers = [];

        $priceIds = array_map(fn (object $p): string => (string) $p->id, $prices);

        if ($priceIds !== []) {
            foreach ($this->table('price_tiers')->whereIn('price_id', $priceIds)->orderBy('tier_order')->get() as $tier) {
                $tiers[(string) $tier->price_id][] = $tier;
            }
        }

        $byVersion = [];

        foreach ($prices as $p) {
            $currency = $this->currencies->get((string) $p->currency);

            $byVersion[(string) $p->plan_version_id][] = new PriceView(
                currency: $currency->code,
                interval: (string) $p->billing_interval,
                intervalCount: (int) $p->interval_count,
                model: PricingModel::from((string) $p->model),
                amount: $p->amount_minor === null ? null : Money::of((int) $p->amount_minor, $currency),
                packageSize: $p->package_size === null ? null : (int) $p->package_size,
                meterKey: $p->meter_key === null ? null : (string) $p->meter_key,
                tiers: array_map(fn (object $t): TierView => new TierView(
                    upTo: $t->up_to === null ? null : (int) $t->up_to,
                    unitAmount: Money::of((int) $t->unit_amount_minor, $currency),
                    flatAmount: Money::of((int) $t->flat_amount_minor, $currency),
                ), $tiers[(string) $p->id] ?? []),
                id: (string) $p->id,
                taxBehavior: (string) ($p->tax_behavior ?? 'exclusive'),
            );
        }

        return $byVersion;
    }

    /**
     * @param  list<string>  $versionIds
     * @return array<string, list<FeatureLimit>>
     */
    private function featuresOf(array $versionIds): array
    {
        if ($versionIds === []) {
            return [];
        }

        $byVersion = [];

        $rows = $this->table('plan_features as pf')
            ->join('features as f', 'f.id', '=', 'pf.feature_id')
            ->select(['pf.plan_version_id', 'f.key', 'pf.limit_value'])
            ->whereIn('pf.plan_version_id', $versionIds)
            ->orderBy('f.key')
            ->get();

        foreach ($rows as $row) {
            $byVersion[(string) $row->plan_version_id][] = new FeatureLimit(
                key: (string) $row->key,
                limit: $row->limit_value === null ? null : (int) $row->limit_value,
            );
        }

        return $byVersion;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

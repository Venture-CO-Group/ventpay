<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Catalog\Domain\PlanRef;
use App\Modules\Catalog\Domain\PlanVersionNotPublishable;
use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\PlanVersionRef;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The catalogue on PostgreSQL.
 *
 * Every write that touches a published version is refused twice: here, with a
 * message the caller can act on, and in the database, for everything that does
 * not come through here.
 */
final class DatabaseCatalogue implements Catalogue
{
    /** @var list<string> */
    private const INTERVALS = ['day', 'week', 'month', 'year'];

    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function createPlan(string $productKey, string $planKey, string $name): PlanRef
    {
        $tenantId = $this->tenants->id();
        $now = Date::now();

        $productId = (string) $this->table('products')->where('key', $productKey)->value('id');

        if ($productId === '') {
            $productId = (string) Str::uuid();

            $this->table('products')->insert([
                'id' => $productId,
                'tenant_id' => $tenantId,
                'key' => $productKey,
                'name' => Str::headline($productKey),
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($this->table('plans')->where('product_id', $productId)->where('key', $planKey)->exists()) {
            throw DuplicateCatalogEntry::plan($planKey);
        }

        $planId = (string) Str::uuid();

        $this->table('plans')->insert([
            'id' => $planId,
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'key' => $planKey,
            'name' => $name,
            'active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'plan.created',
            resourceType: 'plan',
            resourceId: $planId,
            actor: $this->actors->actor(),
            changes: ['product_key' => $productKey, 'plan_key' => $planKey, 'name' => $name],
        );

        return new PlanRef($planId, $productId, $planKey, $name);
    }

    public function draftVersion(string $planId): PlanVersionRef
    {
        if (! $this->table('plans')->where('id', $planId)->exists()) {
            throw new InvalidArgumentException("No plan {$planId} in this tenant.");
        }

        $next = (int) $this->table('plan_versions')->where('plan_id', $planId)->max('version') + 1;
        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->table('plan_versions')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'plan_id' => $planId,
                'version' => $next,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two drafts racing for the same number. A conflict, not a 500:
            // the caller can simply ask again.
            throw DuplicateCatalogEntry::planVersion($next);
        }

        $this->audit->record(
            action: 'plan_version.drafted',
            resourceType: 'plan_version',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['plan_id' => $planId, 'version' => $next],
        );

        return new PlanVersionRef($id, $planId, $next);
    }

    public function addPrice(
        string $planVersionId,
        Currency $currency,
        string $interval,
        PricingModel $model,
        ?Money $amount = null,
        ?PriceDefinition $definition = null,
        int $intervalCount = 1,
        TaxBehavior $taxBehavior = TaxBehavior::Exclusive,
    ): PriceRef {
        $this->assertDraft($planVersionId);

        if (! in_array($interval, self::INTERVALS, true)) {
            throw new InvalidArgumentException("'{$interval}' is not a billing interval.");
        }

        if ($amount !== null && ! $amount->currency->is($currency)) {
            throw new InvalidArgumentException('The amount is in a different currency than the price.');
        }

        $definition ??= $this->definitionFor($model, $currency, $amount);

        $id = (string) Str::uuid();
        $now = Date::now();

        // The price and its tiers are one write. Half a tiered price — a row
        // with no tiers — would publish happily and then fail every lookup,
        // and the freeze means it could never be repaired.
        $this->database->connection()->transaction(function () use (
            $id, $planVersionId, $currency, $interval, $intervalCount, $model, $amount, $definition, $now, $taxBehavior
        ): void {
            $this->table('prices')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'plan_version_id' => $planVersionId,
                'currency' => $currency->code,
                'billing_interval' => $interval,
                'interval_count' => $intervalCount,
                'model' => $model->value,
                // A tiered price carries its amounts on the tiers; anything
                // else has one, and the definition guaranteed it above.
                'amount_minor' => $model->isTiered() ? null : $definition->amount?->amountMinor,
                'package_size' => $definition->packageSize,
                'meter_key' => $definition->meterKey,
                'tax_behavior' => $taxBehavior->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($definition->tiers as $order => $tier) {
                $this->table('price_tiers')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'price_id' => $id,
                    'tier_order' => $order + 1,
                    'up_to' => $tier->upTo,
                    'unit_amount_minor' => $tier->unitAmountMinor,
                    'flat_amount_minor' => $tier->flatAmountMinor,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: 'price.added',
                resourceType: 'price',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'plan_version_id' => $planVersionId,
                    'currency' => $currency->code,
                    'interval' => $interval,
                    'model' => $model->value,
                    'amount_minor' => $amount?->amountMinor,
                    'tiers' => count($definition->tiers),
                    'tax_behavior' => $taxBehavior->value,
                ],
            );
        });

        return new PriceRef($id, $planVersionId, $currency->code, $interval, $intervalCount, $definition, $amount, $taxBehavior);
    }

    public function setFeature(string $planVersionId, string $featureKey, ?int $limit): void
    {
        $this->assertDraft($planVersionId);

        $tenantId = $this->tenants->id();
        $now = Date::now();

        $featureId = (string) $this->table('features')->where('key', $featureKey)->value('id');

        if ($featureId === '') {
            $featureId = (string) Str::uuid();

            $this->table('features')->insert([
                'id' => $featureId,
                'tenant_id' => $tenantId,
                'key' => $featureKey,
                'name' => Str::headline($featureKey),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // updateOrInsert on a draft: correcting a limit before publishing is
        // the most ordinary thing an editor does, and a unique violation
        // turned into a 500. The freeze still guards a published version.
        $existing = (string) $this->table('plan_features')
            ->where('plan_version_id', $planVersionId)
            ->where('feature_id', $featureId)
            ->value('id');

        if ($existing !== '') {
            // Only what changed. updateOrInsert would have written the id and
            // created_at from the insert branch on every edit, giving the row
            // a new identity and lying about when it appeared — and the M4
            // entitlements will reference these rows.
            $this->table('plan_features')->where('id', $existing)->update([
                'limit_value' => $limit,
                'updated_at' => $now,
            ]);
        } else {
            $this->table('plan_features')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'plan_version_id' => $planVersionId,
                'feature_id' => $featureId,
                'limit_value' => $limit,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $this->audit->record(
            action: 'plan_feature.set',
            resourceType: 'plan_version',
            resourceId: $planVersionId,
            actor: $this->actors->actor(),
            changes: ['feature_key' => $featureKey, 'limit' => $limit],
        );
    }

    public function publish(string $planVersionId): PlanVersionRef
    {
        $version = $this->versionRow($planVersionId);

        if ($version->published_at !== null) {
            throw PlanVersionPublished::of($planVersionId);
        }

        if (! $this->table('prices')->where('plan_version_id', $planVersionId)->exists()) {
            // A published version with no price can be subscribed to, and the
            // billing run is where that would surface — long after the sale.
            throw PlanVersionNotPublishable::withoutPrice($planVersionId);
        }

        $tierlessTiered = $this->table('prices')
            ->where('plan_version_id', $planVersionId)
            ->whereIn('model', ['tiered_graduated', 'tiered_volume'])
            ->whereNotExists(fn ($query) => $query
                ->from('price_tiers')
                ->whereColumn('price_tiers.price_id', 'prices.id'))
            ->exists();

        if ($tierlessTiered) {
            // Publishing freezes it, so a tiered price with no tiers would
            // fail every lookup for ever with no way to repair it.
            throw PlanVersionNotPublishable::withoutTiers($planVersionId);
        }

        $now = Date::now();

        $this->table('plan_versions')->where('id', $planVersionId)->update([
            'published_at' => $now,
            'effective_from' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'plan_version.published',
            resourceType: 'plan_version',
            resourceId: $planVersionId,
            actor: $this->actors->actor(),
            changes: ['plan_id' => (string) $version->plan_id, 'version' => (int) $version->version],
        );

        return new PlanVersionRef(
            $planVersionId,
            (string) $version->plan_id,
            (int) $version->version,
            $now->toIso8601String(),
        );
    }

    public function currentVersion(string $planId): ?PlanVersionRef
    {
        $row = $this->table('plan_versions')
            ->where('plan_id', $planId)
            ->whereNotNull('published_at')
            ->orderByDesc('version')
            ->first();

        return $row === null ? null : new PlanVersionRef(
            (string) $row->id,
            (string) $row->plan_id,
            (int) $row->version,
            (string) $row->published_at,
        );
    }

    public function version(string $planVersionId): PlanVersionRef
    {
        $row = $this->versionRow($planVersionId);

        return new PlanVersionRef(
            (string) $row->id,
            (string) $row->plan_id,
            (int) $row->version,
            $row->published_at === null ? null : (string) $row->published_at,
        );
    }

    public function plan(string $planId): PlanRef
    {
        $row = $this->table('plans')->where('id', $planId)->first();

        if ($row === null) {
            // "Not in this tenant" and "does not exist" read the same, which
            // is what row level security makes true rather than polite.
            throw new InvalidArgumentException("No plan {$planId} in this tenant.");
        }

        return new PlanRef(
            (string) $row->id,
            (string) $row->product_id,
            (string) $row->key,
            (string) $row->name,
        );
    }

    public function planByKey(string $productKey, string $planKey): ?PlanRef
    {
        $id = $this->table('plans')
            ->join('products', 'products.id', '=', 'plans.product_id')
            ->where('products.key', $productKey)
            ->where('plans.key', $planKey)
            ->value('plans.id');

        return $id === null ? null : $this->plan((string) $id);
    }

    public function planRank(string $planId): int
    {
        $plan = $this->plan($planId);
        $prices = [];

        foreach ($this->table('plans')->where('product_id', $plan->productId)->pluck('id') as $id) {
            $version = $this->currentVersion((string) $id);

            if ($version === null) {
                continue;
            }

            foreach ($this->table('prices')->where('plan_version_id', $version->id)->where('billing_interval', 'month')->where('interval_count', 1)
                ->whereNotNull('amount_minor')->get(['currency', 'amount_minor']) as $price) {
                $prices[(string) $id][(string) $price->currency] = (int) $price->amount_minor;
            }
        }

        $own = $prices[$planId] ?? [];
        ksort($own);
        $currency = array_key_first($own);

        return $currency === null
            ? 0
            : count(array_filter($prices, fn (array $of): bool => isset($of[$currency]) && $of[$currency] < $own[$currency]));
    }

    public function priceFor(string $planVersionId, string $currency, string $interval, int $intervalCount = 1): PriceRef
    {
        $version = $this->versionRow($planVersionId);

        if ($version->published_at === null) {
            // A draft is not for sale. Pricing against one would let an
            // unfinished version reach an invoice.
            throw new InvalidArgumentException("Plan version {$planVersionId} is not published.");
        }

        $row = $this->table('prices')
            ->where('plan_version_id', $planVersionId)
            ->where('currency', $currency)
            ->where('billing_interval', $interval)
            ->where('interval_count', $intervalCount)
            ->first();

        if ($row === null) {
            throw PriceNotAvailable::for($planVersionId, $currency, $interval);
        }

        return $this->toPriceRef($row);
    }

    public function featuresFor(string $planVersionId): array
    {
        $rows = $this->table('plan_features')
            ->join('features', 'features.id', '=', 'plan_features.feature_id')
            ->where('plan_features.plan_version_id', $planVersionId)
            ->get(['features.key', 'plan_features.limit_value']);

        $features = [];

        foreach ($rows as $row) {
            $features[(string) $row->key] = $row->limit_value === null ? null : (int) $row->limit_value;
        }

        return $features;
    }

    private function definitionFor(PricingModel $model, Currency $currency, ?Money $amount): PriceDefinition
    {
        if ($model->isTiered()) {
            throw new InvalidArgumentException('A tiered price needs its tiers; pass a PriceDefinition.');
        }

        $amount ??= Money::zero($currency);

        return match ($model) {
            PricingModel::Flat => PriceDefinition::flat($amount),
            PricingModel::PerUnit => PriceDefinition::perUnit($amount),
            default => throw new InvalidArgumentException(
                "The '{$model->value}' model needs a PriceDefinition of its own."
            ),
        };
    }

    public function pricesByIds(array $priceIds): array
    {
        if ($priceIds === []) {
            return [];
        }

        $rows = $this->table('prices')->whereIn('id', array_values(array_unique($priceIds)))->get();

        // The tiers of every tiered price in ONE query. Per price it is a
        // query each, and the caller that motivated this method holds every
        // subscription item a tenant has: five thousand tiered prices meant
        // five thousand extra round trips in a single request, on the same
        // database the payment path uses.
        $tiers = $this->tiersFor(
            $rows->filter(fn (object $row): bool => PricingModel::from((string) $row->model)->isTiered())
                ->pluck('id')
                ->map(fn (mixed $id): string => (string) $id)
                ->all()
        );

        $refs = [];

        foreach ($rows as $row) {
            $refs[(string) $row->id] = $this->toPriceRef($row, $tiers[(string) $row->id] ?? []);
        }

        return $refs;
    }

    /**
     * Tiers for several prices at once, keyed by price.
     *
     * @param  list<string>  $priceIds
     * @return array<string, list<Tier>>
     */
    private function tiersFor(array $priceIds): array
    {
        if ($priceIds === []) {
            return [];
        }

        $tiers = [];

        $rows = $this->table('price_tiers')
            ->whereIn('price_id', $priceIds)
            ->orderBy('price_id')
            ->orderBy('tier_order')
            ->get();

        foreach ($rows as $row) {
            $tiers[(string) $row->price_id][] = new Tier(
                upTo: $row->up_to === null ? null : (int) $row->up_to,
                unitAmountMinor: (int) $row->unit_amount_minor,
                flatAmountMinor: (int) $row->flat_amount_minor,
            );
        }

        return $tiers;
    }

    /**
     * @param  list<Tier>|null  $tiers  already loaded, when the caller batched them
     */
    private function toPriceRef(object $row, ?array $tiers = null): PriceRef
    {
        $currency = $this->currencies->get((string) $row->currency);
        $model = PricingModel::from((string) $row->model);

        $definition = match (true) {
            $model->isTiered() => PriceDefinition::tiered(
                $model,
                $currency,
                $tiers ?? $this->tiersOf((string) $row->id),
            ),
            $model === PricingModel::Package => PriceDefinition::package(
                Money::of((int) $row->amount_minor, $currency),
                (int) $row->package_size
            ),
            $model === PricingModel::Metered => PriceDefinition::metered(
                Money::of((int) $row->amount_minor, $currency),
                (string) $row->meter_key
            ),
            $model === PricingModel::PerUnit => PriceDefinition::perUnit(Money::of((int) $row->amount_minor, $currency)),
            default => PriceDefinition::flat(Money::of((int) $row->amount_minor, $currency)),
        };

        return new PriceRef(
            id: (string) $row->id,
            planVersionId: (string) $row->plan_version_id,
            currency: (string) $row->currency,
            interval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            definition: $definition,
            amount: $row->amount_minor === null ? null : Money::of((int) $row->amount_minor, $currency),
            taxBehavior: TaxBehavior::from((string) ($row->tax_behavior ?? 'exclusive')),
        );
    }

    /**
     * @return list<Tier>
     */
    private function tiersOf(string $priceId): array
    {
        return $this->table('price_tiers')
            ->where('price_id', $priceId)
            ->orderBy('tier_order')
            ->get()
            ->map(fn (object $row): Tier => new Tier(
                upTo: $row->up_to === null ? null : (int) $row->up_to,
                unitAmountMinor: (int) $row->unit_amount_minor,
                flatAmountMinor: (int) $row->flat_amount_minor,
            ))
            ->all();
    }

    private function assertDraft(string $planVersionId): void
    {
        if ($this->versionRow($planVersionId)->published_at !== null) {
            throw PlanVersionPublished::of($planVersionId);
        }
    }

    public function productKeysOf(array $planVersionIds): array
    {
        // Ids, not free text: a non-uuid would fail Postgres' cast with the
        // value in the exception message.
        $ids = array_values(array_unique(array_filter($planVersionIds, fn (string $id): bool => Str::isUuid($id))));

        if ($ids === []) {
            return [];
        }

        $keys = [];

        foreach ($this->table('plan_versions')
            ->join('plans', 'plans.id', '=', 'plan_versions.plan_id')
            ->join('products', 'products.id', '=', 'plans.product_id')
            ->whereIn('plan_versions.id', $ids)
            ->select(['plan_versions.id', 'products.key'])
            ->get() as $row) {
            $keys[(string) $row->id] = (string) $row->key;
        }

        return $keys;
    }

    private function versionRow(string $planVersionId): object
    {
        $row = $this->table('plan_versions')->where('id', $planVersionId)->first();

        if ($row === null) {
            // Another tenant's version is "no such version" from here: the
            // query runs behind row level security, and the answer must not
            // tell the caller that one exists somewhere else.
            throw new InvalidArgumentException("No plan version {$planVersionId} in this tenant.");
        }

        return $row;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Domain\EntitlementAccess;
use App\Modules\Entitlements\Domain\EntitlementResolver;
use App\Modules\Entitlements\Domain\EntitlementSnapshot;
use App\Modules\Entitlements\Domain\SubscriptionFacts;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Closure;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The entitlement answer, cached and versioned (specifikáció 15.3).
 *
 * Three jobs, and the middle one is the reason this class is not just a query:
 *
 * It answers fast, because the consuming app asks on every request that
 * touches a limit. The cache holds the computed snapshot for a few minutes,
 * and it is invalidated by the events that can change it rather than left to
 * expire — a customer who has just paid should not wait out a TTL.
 *
 * It notices CHANGE. A snapshot row and an `entitlement.changed` event are
 * written when the etag differs from the last one, and never otherwise. An
 * event per read would teach every consumer to ignore the signal, and then the
 * one that matters arrives into the noise.
 *
 * And it keeps the history. "What could this customer do on the fourteenth"
 * is the question that arrives months later, and only a versioned record
 * answers it.
 */
final readonly class DatabaseEntitlements implements Entitlements
{
    /**
     * The generation counter lives longer than the snapshots it keys.
     *
     * A week, because the alternative failure is silent: if the counter
     * expired while a snapshot under an older generation survived, a reader
     * would fall back to generation zero and find it.
     */
    private const GENERATION_TTL = 604_800;

    /**
     * Bumped whenever `EntitlementSnapshot`'s own shape changes (S-a,
     * security review PR #97): a snapshot cached under the TTL (up to 300 s)
     * straddles a deploy that adds a typed property — `planId` (B1, wizard
     * packet 1) — and an object unserialized from before that property
     * existed leaves it UNINITIALIZED rather than null, which throws on
     * first access ("must not be accessed before initialization") instead
     * of answering with an old-but-valid value. A version segment in the key
     * makes that old entry a plain cache miss instead of a crash: the next
     * read recomputes, under a key the old entry never occupied.
     */
    private const CACHE_KEY_VERSION = 'v5';

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Catalogue $catalogue,
        private Customers $customers,
        private Subscriptions $subscriptions,
        private Outbox $outbox,
        private CacheRepository $cache,
        private EntitlementResolver $resolver,
    ) {}

    public function forCustomer(string $customerId): EntitlementSnapshot
    {
        return $this->cached($customerId, null, function () use ($customerId): EntitlementSnapshot {
            $snapshot = $this->resolver->resolve($customerId, $this->factsFor($customerId));

            // Recorded before it is cached: a snapshot the consuming app acts
            // on while no row explains where it came from is exactly the gap
            // the history exists to close.
            $this->recordIfChanged($snapshot);

            return $snapshot;
        });
    }

    public function forProduct(string $externalRef, string $productKey): ?EntitlementSnapshot
    {
        $customer = $this->customers->findByExternalRef($externalRef);

        if ($customer === null) {
            return null;
        }

        return $this->cached($customer->id, $productKey, fn (): EntitlementSnapshot => $this->resolver->resolve(
            $customer->id,
            $this->productFacts($customer->id, $productKey),
            $productKey,
            $this->tenants->mode()->isLive(),
        ));
    }

    /**
     * @param  Closure(): EntitlementSnapshot  $compute
     */
    private function cached(string $customerId, ?string $productKey, Closure $compute): EntitlementSnapshot
    {
        // The generation is read BEFORE the snapshot is computed, and the
        // answer is written under it. If an invalidation lands while this
        // computation is running, the generation moves and what we write is
        // orphaned under the old key — nobody reads it again. Without that,
        // a `put` arriving after a `forget` restores the stale entitlement
        // with a fresh TTL, and a cancelled customer keeps the product.
        $generation = $this->generation($customerId);
        $key = $this->key($customerId, $generation, $productKey);
        $cached = $this->remember(fn () => $this->cache->get($key));

        if ($cached instanceof EntitlementSnapshot) {
            return $cached;
        }

        $snapshot = $compute();

        $this->remember(fn () => $this->cache->put(
            $key,
            $snapshot,
            (int) Config::get('ventpay.entitlements.cache_ttl', 300)
        ));

        return $snapshot;
    }

    public function record(string $customerId): void
    {
        $this->recordIfChanged($this->resolver->resolve($customerId, $this->factsFor($customerId)));
    }

    public function forExternalRef(string $externalRef): ?EntitlementSnapshot
    {
        // Through the contract, not the table. The module boundary test caught
        // this reading `customers` directly — and the day Customers renames a
        // column, this breaks with no import anybody could have grepped for.
        $customer = $this->customers->findByExternalRef($externalRef);

        return $customer === null ? null : $this->forCustomer($customer->id);
    }

    public function forget(string $customerId): void
    {
        // NOT through remember(). Reading may fail open — the database can
        // answer — but an invalidation that fails silently is worse than an
        // error: the relay marks the event delivered, never retries it, and
        // the old entitlement is served until the TTL runs out. Letting this
        // throw is what makes the outbox retry it, which is the whole reason
        // the event exists.
        $key = $this->generationKey($customerId);

        // Increment, not delete: a counter that only goes up cannot be raced
        // into serving an older value, and a reader that computed under the
        // previous generation writes somewhere nobody looks.
        if ($this->cache->add($key, 1, self::GENERATION_TTL) === false) {
            $this->cache->increment($key);
        }
    }

    /**
     * Which generation of this customer's entitlement is current.
     *
     * Missing means zero — a customer nobody has invalidated yet. The counter
     * outlives the snapshots it keys on purpose: if it expired first, a reader
     * could fall back to generation zero and find a stale entry still sitting
     * there.
     */
    private function generation(string $customerId): int
    {
        return (int) ($this->remember(fn () => $this->cache->get($this->generationKey($customerId))) ?? 0);
    }

    private function generationKey(string $customerId): string
    {
        return 'ventpay:entitlements:generation:'.$this->tenants->id().':'.$customerId;
    }

    /**
     * The cache, treated as an optimisation rather than a dependency.
     *
     * The whole premise of this packet is that a consuming app survives ventPay
     * being unreachable. A ventPay that cannot answer because Redis is down
     * would be the same failure one layer in — and the database alone can
     * answer every question here, a little slower.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $work
     * @return TReturn|null
     */
    private function remember(Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            Log::warning('The entitlement cache is unavailable; answering from the database.', [
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * The product's own subscriptions, and what a suite holding it grants.
     *
     * Of two that give full access (a payment in its grace period included), the LARGER plan is the answer, whichever ends
     * later: a suite must not bring smaller limits back to an app somebody
     * raised on its own, and a small plan left over from before the suite must
     * not hide the larger one the suite contains. Limits are never merged.
     * Everything less than paid for is left to the resolver, as ever.
     *
     * @return list<SubscriptionFacts>
     */
    private function productFacts(string $customerId, string $productKey): array
    {
        $own = $this->factsFor($customerId, $productKey);
        $suites = [];

        foreach ((array) Config::get('ventpay.entitlements.suites', []) as $suite => $tiers) {
            if ($suite === $productKey) {
                continue;
            }

            foreach ($this->factsFor($customerId, (string) $suite) as $facts) {
                $terms = $tiers[$facts->planKey][$productKey] ?? null;
                $included = $terms === null ? null : $this->included($facts, $productKey, $terms);

                if ($included !== null) {
                    $suites[] = $included;
                }
            }
        }

        $paidOwn = array_values(array_filter($own, $this->isPaidFor(...)));
        $paidSuites = array_values(array_filter($suites, $this->isPaidFor(...)));

        if ($paidOwn === [] || $paidSuites === []) {
            return [...$own, ...$suites];
        }

        [$ownBest, $ownSize] = $this->largest($paidOwn);
        [$suiteBest, $suiteSize] = $this->largest($paidSuites);

        if ($ownSize === null) {
            // Agreed by hand, yearly only, another currency: nobody can say it is the smaller one,
            // so what the customer bought for this app stands.
            Log::warning('An app plan cannot be compared with the one in the suite; the app\'s own plan answers.', [
                'product' => $productKey,
                'plan' => $ownBest->planKey,
            ]);

            return [$ownBest];
        }

        $difference = $ownSize <=> ($suiteSize ?? -1);

        // The same size: the one that is not behind on its payment.
        if ($difference === 0) {
            $difference = $ownBest->state === SubscriptionState::PastDue ? -1 : 1;
        }

        // One, not the whole side: the resolver would pick the longest-lasting of them.
        return [$difference > 0 ? $ownBest : $suiteBest];
    }

    /**
     * @param  non-empty-list<SubscriptionFacts>  $paid
     * @return array{SubscriptionFacts, int|null} the largest, and its size (null: cannot be compared)
     */
    private function largest(array $paid): array
    {
        $best = $paid[0];
        $size = $this->planSize($best);

        foreach (array_slice($paid, 1) as $facts) {
            $other = $this->planSize($facts);

            // One that cannot be compared is never dropped for one that can.
            $larger = $size !== null && ($other === null || $other > $size);
            $sameButPaid = $other === $size && $best->state === SubscriptionState::PastDue && $facts->state !== SubscriptionState::PastDue;

            if ($larger || $sameButPaid) {
                [$best, $size] = [$facts, $other];
            }
        }

        return [$best, $size];
    }

    private function isPaidFor(SubscriptionFacts $facts): bool
    {
        return $facts->state !== SubscriptionState::Trialing && EntitlementResolver::accessFor($facts->state) === EntitlementAccess::Full;
    }

    /**
     * How large an app's plan is among that app's plans: its place in the
     * catalogue's own price order; null when it has no place there. A plan the
     * catalogue does not hold (ventWatch's Civil) is the smallest.
     */
    private function planSize(SubscriptionFacts $facts): ?int
    {
        return $facts->planId === null ? -1 : $this->catalogue->planRank($facts->planId);
    }

    /**
     * The suite's subscription, told as the app's plan it contains: the suite's
     * state and dates, the app plan's key and limits. No quantity: the suite's
     * is not the app's seat count, which is `people.max` where the terms take it.
     *
     * @param  array{plan?: string, name?: string, limits?: array<string, int|null>, from_suite?: list<string>}  $terms
     */
    private function included(SubscriptionFacts $suite, string $productKey, array $terms): ?SubscriptionFacts
    {
        $planId = null;
        $features = [];

        if (isset($terms['plan'])) {
            $planId = $this->catalogue->planByKey($productKey, $terms['plan'])?->id;
            $version = $planId === null ? null : $this->catalogue->currentVersion($planId);

            if ($version === null) {
                // Somebody paid for this and gets nothing: a person has to look.
                Log::error('A suite contains a plan the catalogue does not sell; it grants nothing.', [
                    'product' => $productKey,
                    'plan' => $terms['plan'],
                ]);

                return null;
            }

            $features = $this->catalogue->featuresFor($version->id);
        }

        $fromSuite = array_flip($terms['from_suite'] ?? []);

        if (array_diff_key($fromSuite, $suite->features) !== []) {
            // Without it the app would read no limit at all, or the app plan's larger one.
            Log::error('A suite version lacks a limit its apps take from it; it grants nothing.', [
                'product' => $productKey,
                'suite_plan' => $suite->planKey,
                'missing' => array_keys(array_diff_key($fromSuite, $suite->features)),
            ]);

            return null;
        }

        return new SubscriptionFacts(
            subscriptionId: $suite->subscriptionId,
            planKey: $terms['plan'] ?? $terms['name'] ?? $suite->planKey,
            state: $suite->state,
            features: array_intersect_key($suite->features, $fromSuite) + ($terms['limits'] ?? []) + $features,
            currentPeriodEnd: $suite->currentPeriodEnd,
            // The app plan's id, not the suite's: a client limited to its own
            // app's plans finds it on its list.
            planId: $planId,
            cancelAtPeriodEnd: $suite->cancelAtPeriodEnd,
        );
    }

    /**
     * @return list<SubscriptionFacts>
     */
    private function factsFor(string $customerId, ?string $productKey = null): array
    {
        $facts = [];
        $subscriptions = $this->subscriptions->forCustomer($customerId);

        if ($productKey !== null) {
            // One query for all of them, and before the facts are built: the
            // other products' plans and features are never even read.
            $products = $this->catalogue->productKeysOf(array_map(
                fn ($subscription): string => $subscription->planVersionId,
                $subscriptions,
            ));

            $subscriptions = array_filter(
                $subscriptions,
                fn ($subscription): bool => ($products[$subscription->planVersionId] ?? null) === $productKey,
            );
        }

        // Only the product-scoped answer tells the units; in one query.
        $quantities = $productKey === null ? [] : $this->subscriptions->quantitiesOf(array_values(array_map(
            fn ($subscription): string => $subscription->id,
            $subscriptions,
        )));

        foreach ($subscriptions as $subscription) {
            $versionId = $subscription->planVersionId;
            $planId = $this->catalogue->version($versionId)->planId;

            $facts[] = new SubscriptionFacts(
                subscriptionId: $subscription->id,
                // Through the catalogue's contract: which plan a version
                // belongs to and what it grants are its answers, not a join
                // this module is entitled to write.
                planKey: $this->catalogue->plan($planId)->key,
                state: $subscription->state,
                features: $this->catalogue->featuresFor($versionId),
                currentPeriodEnd: $subscription->currentPeriodEnd,
                // B1 (wizard packet 1 review): `PlanAllowList` compares ids,
                // never keys — resolved via the same `Catalog` contract call
                // above, not a second one.
                planId: $planId,
                cancelAtPeriodEnd: $subscription->cancelAtPeriodEnd,
                quantity: $quantities[$subscription->id] ?? null,
            );
        }

        return $facts;
    }

    private function recordIfChanged(EntitlementSnapshot $snapshot): void
    {
        $latest = $this->snapshots()
            ->where('customer_id', $snapshot->customerId)
            ->orderByDesc('version')
            ->first();

        if ($latest !== null && (string) $latest->etag === $snapshot->etag) {
            // The same entitlement. No row, no event — and that silence is the
            // point: it is what makes `entitlement.changed` mean something.
            return;
        }

        $version = (int) ($latest->version ?? 0) + 1;
        $now = Date::now();

        try {
            // In a nested transaction, which PostgreSQL makes a SAVEPOINT. A
            // failed statement aborts its whole transaction, so catching the
            // unique violation without one leaves the connection poisoned —
            // and this is a public contract: the first module that asks for an
            // entitlement inside a transaction would lose its entire write.
            //
            // The event is inside it too: a snapshot row with no event is a
            // change nobody is told about, and an event with no row is a
            // change nothing explains.
            $this->database->connection()->transaction(function () use ($snapshot, $version, $now): void {
                $this->snapshots()->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'customer_id' => $snapshot->customerId,
                    'version' => $version,
                    'plan_key' => $snapshot->plan,
                    'status' => $snapshot->status,
                    'access' => $snapshot->access->value,
                    'features' => json_encode((object) $snapshot->features, JSON_THROW_ON_ERROR),
                    'valid_until' => $snapshot->validUntil,
                    'etag' => $snapshot->etag,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->outbox->record(new OutboxEvent('entitlement.changed', [
                    'customer_id' => $snapshot->customerId,
                    'version' => $version,
                    'plan' => $snapshot->plan,
                    'status' => $snapshot->status,
                    'access' => $snapshot->access->value,
                    'etag' => $snapshot->etag,
                    // The family app's OWN reference — through the contract,
                    // not the table (M6 family-integration): a consumer that
                    // only knows its own reference cannot tell which of its
                    // tenants this snapshot is about from `customer_id` alone.
                    'customer_ref' => $this->customers->externalRefOf($snapshot->customerId),
                    // Additive, after `customer_ref` (Vemoa M3.4).
                    'cancel_at_period_end' => $snapshot->cancelAtPeriodEnd,
                ]));
            });
        } catch (UniqueConstraintViolationException) {
            // Two readers computed the same next version at once. One of them
            // wrote it; the other has nothing to add, and the event belongs to
            // the writer — publishing it twice would make one change look like
            // two.
            return;
        }

    }

    private function key(string $customerId, int $generation, ?string $productKey): string
    {
        // The tenant is in the key, not only in the query. A cache is shared
        // process-wide, and a customer id that collided across tenants would
        // serve one tenant's entitlement to another.
        //
        // The version segment (S-a) is what makes a pre-deploy entry simply
        // absent under this key rather than found and then exploded on first
        // property access.
        // The same generation for every product, so one `forget` drops them
        // all. The product is hashed: it is caller input.
        return 'ventpay:entitlements:'.self::CACHE_KEY_VERSION.':'.$this->tenants->id().':'.$customerId.':'.$generation
            .($productKey === null ? '' : ':'.hash('sha256', $productKey));
    }

    private function snapshots(): Builder
    {
        return $this->database->connection()->table('entitlement_snapshots');
    }
}

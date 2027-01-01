<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ventHub árulta katalógus (tulajdonosi döntés, 2026-12-27: a ventureco.app árai megerősítve): a ventSuite
 * csomagjai és az appok a `venthub` bérlőn, nettó EUR, havi és éves árral.
 */
function venthub_tenant(): Tenant
{
    return Tenant::query()->create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
}

/** @return list<array<string, string>> */
function venthub_rows(): array
{
    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--json' => true]))->toBe(0);

    return json_decode(trim(Artisan::output()), true, 512, JSON_THROW_ON_ERROR);
}

it('minden csomagból egy publikált verzió készül, havi és éves EUR árral, és a ventHub sorai ezekre mutatnak', function () {
    $tenant = venthub_tenant();
    $rows = venthub_rows();

    expect($rows)->toHaveCount(64)
        ->and(array_unique(array_column($rows, 'currency')))->toBe(['EUR']);

    app(TenantContext::class)->runFor($tenant->id, function () use ($rows) {
        $catalogue = app(Catalogue::class);
        $price = function (string $app, string $tier, string $interval) use ($rows, $catalogue): array {
            $row = array_values(array_filter($rows, fn ($r) => [$r['app'], $r['tier'], $r['interval']] === [$app, $tier, $interval]))[0];
            $price = $catalogue->priceFor($row['id'], 'EUR', $interval);

            return [$price->definition->model, $price->amount?->amountMinor, $row['unit'] ?? null];
        };

        // 449 € a month paid yearly is 5 388 € a year; paid monthly it is 539 €.
        expect($price('ventsuite', 'team', 'year'))->toBe([PricingModel::Flat, 538_800, null])
            ->and($price('ventsuite', 'team', 'month'))->toBe([PricingModel::Flat, 53_900, null])
            ->and($price('venttask', 'team', 'month'))->toBe([PricingModel::PerUnit, 800, 'person'])
            ->and($price('ventcookie', 'pro', 'year'))->toBe([PricingModel::PerUnit, 22_800, 'domain'])
            ->and($price('ventvault', 'personal', 'month'))->toBe([PricingModel::Flat, 400, null])
            ->and(DB::table('plans')->count())->toBe(32)
            ->and(DB::table('plan_versions')->whereNull('published_at')->count())->toBe(0);
    }, Mode::Test);
});

it('a ventWatch csomagjai a teljes korlátkészletet viszik (null = korlátlan, kapcsoló 0/1)', function () {
    $tenant = venthub_tenant();
    $rows = venthub_rows();
    // starter | growth | business; a kulcsok a ventWatch `Billing\Domain\Entitlement` enumjáé.
    $expected = [
        'topics.max' => [3, 10, 30],
        'mentions.monthly' => [10_000, 50_000, 250_000],
        'sources.tier' => [2, 3, 4],
        'social.owned.max' => [3, 10, 30],
        'social.reseller.enabled' => [0, 1, 1],
        'x.posts.monthly' => [0, 10_000, 50_000],
        'ai.tokens.monthly' => [100_000, 1_000_000, 5_000_000],
        'youtube.units.daily' => [100, 300, 1000],
        'digests.daily.max' => [1, 3, 10],
        'crisis.enabled' => [0, 1, 1],
        'api.enabled' => [0, 1, 1],
        'client_accounts.max' => [0, 0, 3],
        'whitelabel.enabled' => [0, 0, 1],
        'retention.months' => [12, 24, 36],
        'backfill.months' => [0, 3, 12],
    ];
    ksort($expected);

    app(TenantContext::class)->runFor($tenant->id, function () use ($rows, $expected) {
        foreach (['starter', 'growth', 'business'] as $column => $tier) {
            $row = array_values(array_filter($rows, fn ($r) => [$r['app'], $r['tier']] === ['ventwatch', $tier]))[0];
            $features = app(Catalogue::class)->featuresFor($row['id']);
            ksort($features);

            expect($features)->toBe(array_map(fn (array $values): int => $values[$column], $expected));
        }
    }, Mode::Test);
});

it('idempotens: másodszor ugyanazokat a sorokat adja, új csomag és verzió nélkül', function () {
    $tenant = venthub_tenant();
    $first = venthub_rows();

    expect(venthub_rows())->toBe($first)
        ->and(app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plan_versions')->count(), Mode::Test))->toBe(32);
});

it('eltérő meglévő csomaghoz nem nyúl, és nem ad hiányos listát', function () {
    $tenant = venthub_tenant();
    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $eur = app(Currencies::class)->get('EUR');
        $version = $catalogue->draftVersion($catalogue->createPlan('ventmail', 'starter', 'Starter')->id);
        $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(9_900, $eur));
        $catalogue->publish($version->id);
    }, Mode::Test);

    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1)
        ->and(Artisan::output())->toContain('ventmail/starter')->not->toContain('BILLING_PLANS_JSON');
});

it('bérlő nélkül nem hoz létre semmit', function () {
    $this->artisan('ventpay:seed-venthub-catalog')->assertFailed();
    $this->artisan('ventpay:seed-venthub-token-packages', ['product' => 'ventsign'])->assertFailed();

    expect(Tenant::query()->where('slug', 'venthub')->exists())->toBeFalse();
});

/*
 * Production ran the first definition of the ventWatch plans (2026-12-27): the reviewed prices, two limits.
 * `--revise-limits` moves them to the full set by publishing a NEW version.
 */

/** @return array<string, string> tier => version id */
function venthub_old_watch_plans(string $tenantId, int $growthMonthly = 46_800): array
{
    return app(TenantContext::class)->runFor($tenantId, function () use ($growthMonthly) {
        $catalogue = app(Catalogue::class);
        $eur = app(Currencies::class)->get('EUR');
        $versions = [];

        foreach ([
            'starter' => ['Starter', 348_000, 34_800, 3, 10_000],
            'growth' => ['Growth', 468_000, $growthMonthly, 10, 50_000],
            'business' => ['Business', 708_000, 70_800, 30, 250_000],
        ] as $tier => [$name, $year, $month, $topics, $mentions]) {
            $version = $catalogue->draftVersion($catalogue->createPlan('ventwatch', $tier, $name)->id);
            $catalogue->addPrice($version->id, $eur, 'year', PricingModel::Flat, Money::of($year, $eur));
            $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of($month, $eur));
            $catalogue->setFeature($version->id, 'topics.max', $topics);
            $catalogue->setFeature($version->id, 'mentions.monthly', $mentions);
            $versions[$tier] = $catalogue->publish($version->id)->id;
        }

        return $versions;
    }, Mode::Test);
}

/** @return array{plans: int, versions: int, prices: int, audit: int} */
function venthub_catalog_counts(string $tenantId): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => [
        'plans' => DB::table('plans')->count(),
        'versions' => DB::table('plan_versions')->count(),
        'prices' => DB::table('prices')->count(),
        'audit' => DB::table('audit_logs')->count(),
    ], Mode::Test);
}

it('a --revise-limits nélkül a régi ventWatch csomagot jelenti és nem nyúl hozzá', function () {
    $tenant = venthub_tenant();
    $old = venthub_old_watch_plans($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1)
        ->and(Artisan::output())->toContain('ventwatch/starter: other limits')->not->toContain('BILLING_PLANS_JSON=');

    app(TenantContext::class)->runFor($tenant->id, function () use ($old) {
        foreach ($old as $version) {
            expect(app(Catalogue::class)->currentVersion(app(Catalogue::class)->version($version)->planId)?->id)->toBe($version);
        }
    }, Mode::Test);
});

it('a --revise-limits új verziót publikál azonos árakkal, a régit érintetlenül hagyja, auditálva', function () {
    $tenant = venthub_tenant();
    $old = venthub_old_watch_plans($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);
    $output = Artisan::output();
    $rows = venthub_rows();

    expect($output)->toContain('Replace ventHub\'s BILLING_PLANS_JSON')->toContain('ventwatch/growth: new version 2');

    app(TenantContext::class)->runFor($tenant->id, function () use ($old, $rows, $output) {
        $catalogue = app(Catalogue::class);

        foreach ($old as $tier => $oldId) {
            $new = $catalogue->currentVersion($catalogue->version($oldId)->planId);
            $listed = array_unique(array_column(array_filter($rows, fn ($r) => [$r['app'], $r['tier']] === ['ventwatch', $tier]), 'id'));

            expect($new?->version)->toBe(2)
                ->and(array_values($listed))->toBe([$new->id])
                ->and($output)->toContain($new->id)
                ->and($catalogue->featuresFor($new->id))->toHaveCount(15)
                ->and($catalogue->featuresFor($oldId))->toHaveCount(2);

            foreach (['month', 'year'] as $interval) {
                expect($catalogue->priceFor($new->id, 'EUR', $interval)->amount?->amountMinor)
                    ->toBe($catalogue->priceFor($oldId, 'EUR', $interval)->amount?->amountMinor);
            }

            expect(DB::table('audit_logs')->where('action', 'plan_version.published')->where('resource_id', $new->id)->exists())->toBeTrue();
        }
    }, Mode::Test);

    // A second run finds nothing to do.
    $after = venthub_catalog_counts($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0)
        ->and(Artisan::output())->not->toContain('new version')->not->toContain('Replace ventHub')
        ->and(venthub_catalog_counts($tenant->id))->toBe($after);
});

it('egyetlen elutasított csomagnál a --revise-limits semmit nem ír', function (Closure $spoil, string $why) {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id, $why === 'another month price' ? 1_000 : 46_800);
    app(TenantContext::class)->runFor($tenant->id, fn () => $spoil(app(Catalogue::class)), Mode::Test);
    $before = venthub_catalog_counts($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(1)
        ->and(Artisan::output())->toContain("ventwatch/growth: {$why}")->not->toContain('BILLING_PLANS_JSON=')
        // Not even the plans that do not exist yet.
        ->and(venthub_catalog_counts($tenant->id))->toBe($before);
})->with([
    'another price' => [fn () => null, 'another month price'],
    // A new version would silently drop what was added by hand.
    'an extra price' => [fn () => venthub_growth_version(function (Catalogue $catalogue, string $version) {
        $huf = app(Currencies::class)->get('HUF');
        $catalogue->addPrice($version, $huf, 'month', PricingModel::Flat, Money::of(190_000, $huf));
    }), 'prices beyond the reviewed ones'],
    'a country price' => [fn () => venthub_growth_version(fn () => null, countryPrice: true), 'prices beyond the reviewed ones'],
    'a tax-inclusive price' => [fn () => venthub_growth_version(fn () => null, monthTax: TaxBehavior::Inclusive), 'prices beyond the reviewed ones'],
    // Publishing over it would silently undo what is waiting in the admin.
    'a pending draft' => [fn (Catalogue $catalogue) => $catalogue->draftVersion(venthub_plan_id('ventwatch', 'growth')), 'an unpublished draft (version 2) is waiting'],
]);

it('a --revise-limits egy tranzakció: félúton elbukva semmi nem marad', function () {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id);
    $before = venthub_catalog_counts($tenant->id);
    $published = 0;

    DB::listen(function (QueryExecuted $query) use (&$published) {
        // The third publish of the run fails, after two went through.
        if (str_starts_with($query->sql, 'update "plan_versions"') && ++$published === 3) {
            throw new RuntimeException('publish down');
        }
    });

    expect(fn () => Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toThrow(RuntimeException::class, 'publish down')
        ->and(venthub_catalog_counts($tenant->id))->toBe($before);
});

it('a --dry-run felsorolja a változást és semmit nem ír', function () {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id);
    $before = venthub_catalog_counts($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true, '--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())
        ->toContain('ventwatch/starter: would publish a new version')
        ->toContain('sources.tier: none -> 2')
        ->toContain('ventmail/starter: would create')
        ->not->toContain('BILLING_PLANS_JSON=')
        ->and(venthub_catalog_counts($tenant->id))->toBe($before);
});

/**
 * A hand-made change on ventwatch/growth: a newer published version with the reviewed EUR prices and old limits,
 * plus whatever `$extra` adds to it.
 */
function venthub_growth_version(Closure $extra, bool $countryPrice = false, TaxBehavior $monthTax = TaxBehavior::Exclusive): void
{
    $catalogue = app(Catalogue::class);
    $eur = app(Currencies::class)->get('EUR');
    $version = $catalogue->draftVersion(venthub_plan_id('ventwatch', 'growth'));
    $catalogue->addPrice($version->id, $eur, 'year', PricingModel::Flat, Money::of(468_000, $eur));
    $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(46_800, $eur), taxBehavior: $monthTax);
    $catalogue->setFeature($version->id, 'topics.max', 10);

    if ($countryPrice) {
        // A draft has no `priceFor()`, so the id is read directly.
        $price = (string) DB::table('prices')->where('plan_version_id', $version->id)->where('billing_interval', 'month')->value('id');
        app(PriceOverrides::class)->set($price, 'RO', Money::of(30_000, $eur));
    } else {
        $extra($catalogue, $version->id);
    }

    $catalogue->publish($version->id);
}

function venthub_plan_id(string $product, string $tier): string
{
    return (string) DB::table('plans')->join('products', 'products.id', '=', 'plans.product_id')
        ->where('products.key', $product)->where('plans.key', $tier)->value('plans.id');
}

it('a --dry-run ugyanazt az okot mondja, és jelzi, hogy az éles futás semmit nem írna', function () {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id);
    app(TenantContext::class)->runFor($tenant->id, fn () => app(Catalogue::class)->draftVersion(venthub_plan_id('ventwatch', 'growth')), Mode::Test);
    $before = venthub_catalog_counts($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true, '--dry-run' => true]))->toBe(1);
    $output = trim(Artisan::output());

    expect($output)->toContain('ventwatch/growth: an unpublished draft (version 2) is waiting')
        ->toEndWith('The real run would write nothing.')
        ->and(venthub_catalog_counts($tenant->id))->toBe($before);
});

it('a --revise-limits a csomagokat az ítélet ELŐTT zárolja', function () {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id);
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries) {
        $queries[] = $query->sql;
    });

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);

    $first = fn (Closure $matches): ?int => array_key_first(array_filter($queries, $matches));
    $lock = $first(fn (string $sql): bool => str_contains($sql, 'from "plans"') && str_ends_with($sql, 'for update'));

    expect($lock)->not->toBeNull()
        ->and($queries[$lock])->toContain('order by "id"')
        ->and($lock)->toBeLessThan($first(fn (string $sql): bool => str_contains($sql, '"plan_versions"')));
});

it('a régi verzión ülő előfizetés a futás után is ugyanazt a verziót, árat és jogosultságot kapja', function () {
    $tenant = venthub_tenant();
    $old = venthub_old_watch_plans($tenant->id);

    [$customer, $subscription, $before] = app(TenantContext::class)->runFor($tenant->id, function () use ($old) {
        $customer = app(Customers::class)->create('Teszt Kft.', null, 'venthub:org_1')->id;
        $subscription = app(Subscriptions::class)->create(customerId: $customer, planVersionId: $old['starter'], currency: 'EUR')->id;
        app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'teszt');
        Cache::flush();

        return [$customer, $subscription, app(Entitlements::class)->forCustomer($customer)];
    }, Mode::Test);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);

    app(TenantContext::class)->runFor($tenant->id, function () use ($old, $customer, $subscription, $before) {
        Cache::flush();
        $after = app(Entitlements::class)->forCustomer($customer);

        expect(app(Subscriptions::class)->find($subscription)->planVersionId)->toBe($old['starter'])
            ->and(app(Catalogue::class)->priceFor($old['starter'], 'EUR', 'month')->amount?->amountMinor)->toBe(34_800)
            ->and($after->etag)->toBe($before->etag)
            ->and($after->features)->toBe(['mentions.monthly' => 10_000, 'topics.max' => 3]);
    }, Mode::Test);
});

it('a teljes, 32 csomagos katalógusban csak a három ventWatch csomag kap új verziót', function () {
    $tenant = venthub_tenant();
    venthub_old_watch_plans($tenant->id);
    // As in production: everything else is there, the three are reported.
    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1);
    $versions = fn (): array => app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plan_versions')
        ->join('plans', 'plans.id', '=', 'plan_versions.plan_id')->join('products', 'products.id', '=', 'plans.product_id')
        ->orderBy('plan_versions.id')->get(['plan_versions.id', 'products.key as product', 'plans.key as tier'])
        ->mapWithKeys(fn (object $row) => [$row->id => "{$row->product}/{$row->tier}"])->all(), Mode::Test);
    $before = $versions();

    expect($before)->toHaveCount(32)
        ->and(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);
    $added = array_diff_key($versions(), $before);
    sort($added);

    expect(array_intersect_key($versions(), $before))->toBe($before)
        ->and($added)->toBe(['ventwatch/business', 'ventwatch/growth', 'ventwatch/starter']);
});

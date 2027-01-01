<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Production holds the first definition of the ventCookie plans (2026-12-27): the reviewed prices without
 * `sites.max` and `scans.monthly`, which ventCookie reads as 0. `--revise-limits` publishes a NEW version.
 */

/** @return array<string, string> tier => version id */
function ventcookie_old_plans(string $tenantId, int $proMonthly = 2_300): array
{
    return app(TenantContext::class)->runFor($tenantId, function () use ($proMonthly): array {
        $catalogue = app(Catalogue::class);
        $eur = app(Currencies::class)->get('EUR');
        $versions = [];

        foreach ([
            'basic' => ['Basic', 9_600, 1_000, 100_000, 600],
            'pro' => ['Pro', 22_800, $proMonthly, 300_000, 4_000],
            'ultimate' => ['Ultimate', 46_800, 4_700, null, 8_000],
        ] as $tier => [$name, $year, $month, $views, $pages]) {
            $version = $catalogue->draftVersion($catalogue->createPlan('ventcookie', $tier, $name)->id);
            $catalogue->addPrice($version->id, $eur, 'year', PricingModel::PerUnit, Money::of($year, $eur));
            $catalogue->addPrice($version->id, $eur, 'month', PricingModel::PerUnit, Money::of($month, $eur));
            $catalogue->setFeature($version->id, 'page_views.per_unit_monthly', $views);
            $catalogue->setFeature($version->id, 'scan_pages.max', $pages);
            $versions[$tier] = $catalogue->publish($version->id)->id;
        }

        return $versions;
    }, Mode::Test);
}

function ventcookie_catalog_tenant(): Tenant
{
    return Tenant::query()->create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
}

function ventcookie_version_count(string $tenantId): int
{
    return app(TenantContext::class)->runFor($tenantId, fn (): int => DB::table('plan_versions')->count(), Mode::Test);
}

it('új verziót publikál a sites.max és scans.monthly korláttal, azonos áron, a régit érintetlenül hagyva', function () {
    $tenant = ventcookie_catalog_tenant();
    $old = ventcookie_old_plans($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1)
        ->and(Artisan::output())->toContain('ventcookie/basic: other limits')
        ->and(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);

    app(TenantContext::class)->runFor($tenant->id, function () use ($old): void {
        $catalogue = app(Catalogue::class);

        foreach (['basic' => 30, 'pro' => 100, 'ultimate' => 300] as $tier => $scans) {
            $new = $catalogue->currentVersion($catalogue->version($old[$tier])->planId);
            $features = $catalogue->featuresFor((string) $new?->id);
            $before = $catalogue->featuresFor($old[$tier]);

            expect($new?->version)->toBe(2)
                ->and($features)->toHaveKey('sites.max')
                ->and($features['sites.max'])->toBeNull()
                ->and($features['scans.monthly'])->toBe($scans)
                ->and(array_intersect_key($features, $before))->toEqual($before)
                ->and($before)->toHaveCount(2);

            foreach (['month', 'year'] as $interval) {
                expect($catalogue->priceFor((string) $new?->id, 'EUR', $interval)->amount?->amountMinor)
                    ->toBe($catalogue->priceFor($old[$tier], 'EUR', $interval)->amount?->amountMinor);
            }
        }
    }, Mode::Test);

    $count = ventcookie_version_count($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0)
        ->and(ventcookie_version_count($tenant->id))->toBe($count);
});

it('a --dry-run felsorolja a változást és semmit nem ír', function () {
    $tenant = ventcookie_catalog_tenant();
    ventcookie_old_plans($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true, '--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('ventcookie/basic: would publish a new version')
        ->toContain('sites.max: none -> unlimited')->toContain('scans.monthly: none -> 30')
        ->and(ventcookie_version_count($tenant->id))->toBe(3);
});

it('eltérő árnál vagy függő vázlatnál semmit nem ír', function (bool $draft, string $why) {
    $tenant = ventcookie_catalog_tenant();
    $old = ventcookie_old_plans($tenant->id, $draft ? 2_300 : 9_900);

    if ($draft) {
        app(TenantContext::class)->runFor($tenant->id, fn () => app(Catalogue::class)->draftVersion(app(Catalogue::class)->version($old['pro'])->planId), Mode::Test);
    }

    $before = ventcookie_version_count($tenant->id);

    expect(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(1)
        ->and(Artisan::output())->toContain("ventcookie/pro: {$why}")
        ->and(ventcookie_version_count($tenant->id))->toBe($before);
})->with([
    'another price' => [false, 'another month price'],
    'a pending draft' => [true, 'an unpublished draft (version 2) is waiting'],
]);

it('a teljes, 32 csomagos katalógusban csak a három ventCookie csomag kap új verziót', function () {
    $tenant = ventcookie_catalog_tenant();
    ventcookie_old_plans($tenant->id);
    // As in production: everything else is there, the three are reported.
    expect(Artisan::call('ventpay:seed-venthub-catalog'))->toBe(1);
    $versions = fn (): array => app(TenantContext::class)->runFor($tenant->id, fn (): array => DB::table('plan_versions')
        ->join('plans', 'plans.id', '=', 'plan_versions.plan_id')->join('products', 'products.id', '=', 'plans.product_id')
        ->orderBy('plan_versions.id')->get(['plan_versions.id', 'products.key as product', 'plans.key as tier'])
        ->mapWithKeys(fn (object $row): array => [$row->id => "{$row->product}/{$row->tier}"])->all(), Mode::Test);
    $before = $versions();

    expect($before)->toHaveCount(32)
        ->and(Artisan::call('ventpay:seed-venthub-catalog', ['--revise-limits' => true]))->toBe(0);
    $added = array_diff_key($versions(), $before);
    sort($added);

    expect(array_intersect_key($versions(), $before))->toBe($before)
        ->and($added)->toBe(['ventcookie/basic', 'ventcookie/pro', 'ventcookie/ultimate']);
});

it('az --only csak a megnevezett terméket bírálja és módosítja, és nem ad részleges BILLING_PLANS_JSON listát', function () {
    $tenant = ventcookie_catalog_tenant();
    ventcookie_old_plans($tenant->id);
    // Another product that also differs: it must be neither revised nor a reason to refuse.
    $other = app(TenantContext::class)->runFor($tenant->id, function (): string {
        $catalogue = app(Catalogue::class);
        $eur = app(Currencies::class)->get('EUR');
        $version = $catalogue->draftVersion($catalogue->createPlan('ventwatch', 'starter', 'Starter')->id);
        $catalogue->addPrice($version->id, $eur, 'month', PricingModel::Flat, Money::of(34_800, $eur));

        return $catalogue->publish($version->id)->planId;
    }, Mode::Test);
    $only = ['--revise-limits' => true, '--only' => 'ventcookie'];

    expect(Artisan::call('ventpay:seed-venthub-catalog', $only + ['--dry-run' => true]))->toBe(0)
        ->and(Artisan::output())->toContain('ventcookie/pro: would publish')->not->toContain('ventwatch')->not->toContain('ventmail')
        ->and(ventcookie_version_count($tenant->id))->toBe(4)
        ->and(Artisan::call('ventpay:seed-venthub-catalog', $only))->toBe(0)
        ->and(Artisan::output())->toContain('ventcookie/pro: new version 2')->not->toContain('BILLING_PLANS_JSON=')
        ->and(ventcookie_version_count($tenant->id))->toBe(7)
        ->and(app(TenantContext::class)->runFor($tenant->id, fn (): ?int => app(Catalogue::class)->currentVersion($other)?->version, Mode::Test))->toBe(1);
});

it('az --only ismeretlen termékkel vagy --revise-limits nélkül elutasít', function (array $options) {
    $tenant = ventcookie_catalog_tenant();

    expect(Artisan::call('ventpay:seed-venthub-catalog', $options))->toBe(1)
        ->and(ventcookie_version_count($tenant->id))->toBe(0);
})->with([
    'unknown product' => [['--revise-limits' => true, '--only' => 'nope']],
    'without revise' => [['--only' => 'ventcookie']],
]);

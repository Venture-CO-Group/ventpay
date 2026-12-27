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

/**
 * A ventWatch előfizetési katalógusa a `ventwatch` bérlőn: öt csomag, csak
 * euróban. Az árak a ventureco.app oldaléi (a havi ár, éves fizetéssel: az
 * éves ár ennek tizenkétszerese; a Starter/Growth/Business havi fizetéssel is
 * meg van hirdetve), a korlátok a ventWatch spec 22.1–22.2 szerintiek, a
 * kulcsnevek és az értékkódolás a ventWatch Billing moduljáé.
 */
function ventwatch_catalog(): array
{
    $tenant = Tenant::query()->where('slug', 'ventwatch')->firstOrFail();

    return app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $plans = [];

        foreach (DB::table('plans')->get(['id', 'key', 'name']) as $plan) {
            $version = $catalogue->currentVersion((string) $plan->id);
            $prices = [];

            foreach (DB::table('prices')->where('plan_version_id', $version->id)->orderBy('billing_interval')->get(['currency', 'billing_interval']) as $row) {
                $price = $catalogue->priceFor($version->id, $row->currency, $row->billing_interval);
                $prices["{$row->currency}/{$row->billing_interval}"] = [
                    $price->definition->model, $price->amount?->amountMinor, $price->intervalCount,
                ];
            }

            $plans[$plan->key] = [
                'name' => $plan->name,
                'version_id' => $version->id,
                'prices' => $prices,
                'features' => $catalogue->featuresFor($version->id),
                'versions' => DB::table('plan_versions')->where('plan_id', $plan->id)->count(),
            ];
        }

        return $plans;
    }, Mode::Test);
}

/** The keys ventWatch's `Billing\Domain\Entitlement` reads — every one, or it falls back to Civil. */
const VENTWATCH_KEYS = [
    'topics.max', 'mentions.monthly', 'sources.tier', 'social.owned.max', 'social.reseller.enabled',
    'x.posts.monthly', 'ai.tokens.monthly', 'youtube.units.daily', 'digests.daily.max', 'crisis.enabled',
    'api.enabled', 'client_accounts.max', 'whitelabel.enabled', 'retention.months', 'backfill.months',
];

it('az öt csomagot euróban seedeli: éves ár = 12 × a meghirdetett havi, havi ár csak ahol meg van hirdetve', function () {
    $this->artisan('ventpay:seed-ventwatch-catalog')->assertSuccessful();

    $plans = ventwatch_catalog();
    $flat = PricingModel::Flat;

    // EUR exponent 2: 290 €/month paid yearly is 3 480 € a year, 348000 minor.
    expect(array_map(fn (array $p) => $p['prices'], $plans))->toEqual([
        'civil' => ['EUR/year' => [$flat, 228_000, 1]],
        'starter' => ['EUR/month' => [$flat, 34_800, 1], 'EUR/year' => [$flat, 348_000, 1]],
        'growth' => ['EUR/month' => [$flat, 46_800, 1], 'EUR/year' => [$flat, 468_000, 1]],
        'business' => ['EUR/month' => [$flat, 70_800, 1], 'EUR/year' => [$flat, 708_000, 1]],
        'agency' => ['EUR/year' => [$flat, 1_548_000, 1]],
    ])->and(array_map(fn (array $p) => $p['name'], $plans))->toEqual([
        'civil' => 'Civil', 'starter' => 'Starter', 'growth' => 'Growth', 'business' => 'Business', 'agency' => 'Agency',
    ]);
});

it('minden csomag a ventWatch által olvasott összes kulcsot hordozza, a ventWatch kódolásával', function () {
    $this->artisan('ventpay:seed-ventwatch-catalog')->assertSuccessful();

    $plans = ventwatch_catalog();

    // Spec 22.1, column by column, in the order of VENTWATCH_KEYS. null = unlimited, 0 = not in
    // the plan, switches 0/1, sources.tier 1–4 (national … full).
    $expected = [
        'civil' => [1, 2_000, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 6, 0],
        'starter' => [3, 10_000, 2, 3, 0, 0, 100_000, 0, 1, 0, 0, 0, 0, 12, 0],
        'growth' => [10, 50_000, 3, 10, 1, 10_000, 1_000_000, 0, 3, 1, 1, 0, 0, 24, 3],
        'business' => [30, 250_000, 4, 30, 1, 50_000, 5_000_000, 0, 10, 1, 1, 3, 1, 36, 12],
        // "egyedi" (X, AI tokens, backfill): the Business value until the owner decides.
        'agency' => [100, 1_000_000, 4, null, 1, 50_000, 5_000_000, 0, null, 1, 1, 50, 1, 36, 12],
    ];

    foreach ($expected as $plan => $values) {
        expect($plans[$plan]['features'])->toEqual(array_combine(VENTWATCH_KEYS, $values), $plan);
    }
});

it('idempotens: másodszor futtatva nem lesz több bérlő, csomag, verzió vagy ár, és ugyanazokat az azonosítókat írja ki', function () {
    Artisan::call('ventpay:seed-ventwatch-catalog');
    $first = ventwatch_catalog();

    expect(Artisan::call('ventpay:seed-ventwatch-catalog'))->toBe(0);
    $output = Artisan::output();

    expect(Tenant::query()->where('slug', 'ventwatch')->count())->toBe(1)
        ->and(ventwatch_catalog())->toEqual($first)
        ->and(array_column($first, 'versions'))->toBe([1, 1, 1, 1, 1])
        ->and($output)->toContain((string) Tenant::query()->where('slug', 'ventwatch')->value('id'));

    foreach ($first as $plan) {
        expect($output)->toContain($plan['version_id']);
    }
});

/** An existing plan on the tenant, published or left as a draft. */
function ventwatch_existing_plan(string $key, ?int $yearlyMinor, bool $publish = true): void
{
    $tenant = Tenant::query()->create(['slug' => 'ventwatch', 'name' => 'ventWatch', 'timezone' => 'Europe/Budapest', 'default_currency' => 'EUR']);

    app(TenantContext::class)->runFor($tenant->id, function () use ($key, $yearlyMinor, $publish) {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('ventwatch', $key, ucfirst($key));
        $version = $catalogue->draftVersion($plan->id);

        if ($yearlyMinor !== null) {
            $eur = app(Currencies::class)->get('EUR');
            $catalogue->addPrice($version->id, $eur, 'year', PricingModel::Flat, Money::of($yearlyMinor, $eur));
        }

        if ($publish) {
            $catalogue->publish($version->id);
        }
    }, Mode::Test);
}

it('egy meglévő, eltérő árú csomaghoz nem nyúl, a többit seedeli, és nem nulla kóddal jelzi', function () {
    ventwatch_existing_plan('civil', 22_800);

    $this->artisan('ventpay:seed-ventwatch-catalog')->assertFailed();

    $plans = ventwatch_catalog();
    expect($plans['civil']['prices']['EUR/year'][1])->toBe(22_800)
        ->and($plans['civil']['versions'])->toBe(1)
        ->and($plans)->toHaveKeys(['starter', 'growth', 'business', 'agency']);
});

it('egy meglévő csomagot, amiből hiányzik a havi ár, nem fogad el felülvizsgáltnak', function () {
    ventwatch_existing_plan('starter', 348_000);

    $this->artisan('ventpay:seed-ventwatch-catalog')
        ->expectsOutputToContain('no month EUR price')
        ->assertFailed();
});

it('egy meglévő, egyező árú, de más jogosultságú csomagot nem fogad el felülvizsgáltnak', function () {
    ventwatch_existing_plan('civil', 228_000);

    $this->artisan('ventpay:seed-ventwatch-catalog')
        ->expectsOutputToContain('other features')
        ->assertFailed();
});

it('egy publikált verzió nélküli csomagot nem publikál helyette, hanem jelzi', function () {
    ventwatch_existing_plan('growth', null, publish: false);

    $this->artisan('ventpay:seed-ventwatch-catalog')
        ->expectsOutputToContain('no published version')
        ->assertFailed();
});

it('nem EUR alapdevizájú meglévő ventwatch bérlőnél nem seedel', function () {
    Tenant::query()->create(['slug' => 'ventwatch', 'name' => 'ventWatch', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);

    $this->artisan('ventpay:seed-ventwatch-catalog')->assertFailed();

    expect(DB::table('plans')->count())->toBe(0);
});

it('éles fizetési kapcsolóval is fut — a katalógus a két világ közös (2026-10-14)', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:seed-ventwatch-catalog')->assertSuccessful();

    expect(ventwatch_catalog())->toHaveCount(5);
});

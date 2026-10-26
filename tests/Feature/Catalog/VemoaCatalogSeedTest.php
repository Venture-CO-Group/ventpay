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
 * A Vemoa előfizetési katalógusa (tulajdonosi döntés, 2026-10-26; Vemoa
 * `docs/runbooks/ventpay-golive.md` 4. pont, `config/billing.php`): három
 * csomag a `vemoa` bérlőn, naptáranként (darabár), havi, nettó, HUF — és a
 * publikált verziók azonosítói, mert a Vemoa `VENTPAY_PLAN_VERSION_*` ezekre
 * mutat.
 */
function vemoa_catalog(): array
{
    $tenant = Tenant::query()->where('slug', 'vemoa')->firstOrFail();

    return app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $plans = [];

        foreach (DB::table('plans')->orderBy('key')->get(['id', 'key', 'name']) as $plan) {
            $version = $catalogue->currentVersion((string) $plan->id);
            $price = $catalogue->priceFor($version->id, 'HUF', 'month');
            $plans[$plan->key] = [
                'name' => $plan->name,
                'version_id' => $version->id,
                'model' => $price->definition->model,
                'amount' => $price->amount?->amountMinor,
                'currency' => $price->currency,
                'interval_count' => $price->intervalCount,
                'features' => $catalogue->featuresFor($version->id),
                'versions' => DB::table('plan_versions')->where('plan_id', $plan->id)->count(),
                'prices' => DB::table('prices')->where('plan_version_id', $version->id)->count(),
            ];
        }

        return $plans;
    }, Mode::Test);
}

it('létrehozza a vemoa bérlőt és a három csomagot: naptáranként, havi, HUF, publikálva', function () {
    $this->artisan('ventpay:seed-vemoa-catalog')->assertSuccessful();

    $plans = vemoa_catalog();

    expect(array_keys($plans))->toBe(['vemoa-pro', 'vemoa-start', 'vemoa-studio'])
        ->and(Tenant::query()->where('slug', 'vemoa')->value('default_currency'))->toBe('HUF');

    foreach ($plans as $plan) {
        expect($plan['model'])->toBe(PricingModel::PerUnit)
            ->and($plan['currency'])->toBe('HUF')
            ->and($plan['interval_count'])->toBe(1)
            ->and($plan['prices'])->toBe(1)
            ->and($plan['versions'])->toBe(1);
    }

    // HUF exponent 0 in ventPay: 4 990 Ft is 4990, never 499000.
    expect($plans['vemoa-start']['amount'])->toBe(4_990)
        ->and($plans['vemoa-pro']['amount'])->toBe(9_990)
        ->and($plans['vemoa-studio']['amount'])->toBe(9_990)
        ->and(array_map(fn ($p) => $p['name'], $plans))->toBe(['vemoa-pro' => 'Pro', 'vemoa-start' => 'Start', 'vemoa-studio' => 'Studio']);
});

it('a csomagok a Vemoa spec 23.2 jogosultságneveit hordozzák (igaz = korlátlan, hamis = 0)', function () {
    $this->artisan('ventpay:seed-vemoa-catalog')->assertSuccessful();

    $plans = vemoa_catalog();

    expect($plans['vemoa-start']['features'])->toEqual([
        'calendars.max' => null, 'bookings.monthly' => null, 'locations.max' => 1, 'automations.max' => 3,
        'passes.enabled' => null, 'card_on_file.enabled' => null, 'inbox.meta.enabled' => 0,
        'inbox.whatsapp.enabled' => 0, 'custom_domain.enabled' => 0, 'platform_fee_bps' => 0,
    ])
        ->and($plans['vemoa-pro']['features']['inbox.whatsapp.enabled'])->toBeNull()
        ->and($plans['vemoa-pro']['features']['custom_domain.enabled'])->toBe(0)
        ->and($plans['vemoa-studio']['features']['locations.max'])->toBeNull()
        ->and($plans['vemoa-studio']['features']['custom_domain.enabled'])->toBeNull();
});

it('kiírja a bérlő és a három publikált verzió azonosítóját a Vemoa env-kulcsaival', function () {
    Artisan::call('ventpay:seed-vemoa-catalog');
    $output = Artisan::output();

    $plans = vemoa_catalog();
    $tenant = Tenant::query()->where('slug', 'vemoa')->value('id');

    expect($output)->toContain("VENTPAY_PLAN_VERSION_START={$plans['vemoa-start']['version_id']}")
        ->and($output)->toContain("VENTPAY_PLAN_VERSION_PRO={$plans['vemoa-pro']['version_id']}")
        ->and($output)->toContain("VENTPAY_PLAN_VERSION_STUDIO={$plans['vemoa-studio']['version_id']}")
        ->and($output)->toContain((string) $tenant);
});

it('idempotens: másodszor futtatva nem lesz több bérlő, csomag, verzió vagy ár, és ugyanazokat az azonosítókat írja ki', function () {
    Artisan::call('ventpay:seed-vemoa-catalog');
    $first = vemoa_catalog();

    Artisan::call('ventpay:seed-vemoa-catalog');
    $output = Artisan::output();
    $second = vemoa_catalog();

    expect(Tenant::query()->where('slug', 'vemoa')->count())->toBe(1)
        ->and($second)->toEqual($first)
        ->and($output)->toContain("VENTPAY_PLAN_VERSION_PRO={$first['vemoa-pro']['version_id']}");
});

it('egy meglévő, eltérő árú csomaghoz nem nyúl, és nem nulla kóddal jelzi az eltérést', function () {
    $tenant = Tenant::query()->create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);

    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('vemoa', 'vemoa-pro', 'Pro');
        $version = $catalogue->draftVersion($plan->id);
        $huf = app(Currencies::class)->get('HUF');
        $catalogue->addPrice($version->id, $huf, 'month', PricingModel::PerUnit, Money::of(8_990, $huf));
        $catalogue->publish($version->id);
    }, Mode::Test);

    $this->artisan('ventpay:seed-vemoa-catalog')->assertFailed();

    $plans = vemoa_catalog();
    expect($plans['vemoa-pro']['amount'])->toBe(8_990)
        ->and($plans['vemoa-pro']['versions'])->toBe(1)
        // The others are still seeded: one drifted plan does not hold the rest back.
        ->and($plans)->toHaveKeys(['vemoa-start', 'vemoa-studio']);
});

it('egy publikált verzió nélküli (félbehagyott) csomagot nem publikál helyette, hanem jelzi', function () {
    $tenant = Tenant::query()->create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);

    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('vemoa', 'vemoa-start', 'Start');
        $catalogue->draftVersion($plan->id);
    }, Mode::Test);

    $this->artisan('ventpay:seed-vemoa-catalog')->assertFailed();

    $published = app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plan_versions')
        ->join('plans', 'plans.id', '=', 'plan_versions.plan_id')
        ->where('plans.key', 'vemoa-start')->whereNotNull('published_at')->count(), Mode::Test);

    expect($published)->toBe(0);
});

it('éles fizetési kapcsolóval is fut — a katalógus a két világ közös (2026-10-14)', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:seed-vemoa-catalog')->assertSuccessful();

    expect(vemoa_catalog())->toHaveCount(3);
});

it('egy meglévő, eltérő jogosultságú csomagot sem fogad el felülvizsgáltnak', function () {
    $tenant = Tenant::query()->create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);

    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('vemoa', 'vemoa-start', 'Start');
        $version = $catalogue->draftVersion($plan->id);
        $huf = app(Currencies::class)->get('HUF');
        $catalogue->addPrice($version->id, $huf, 'month', PricingModel::PerUnit, Money::of(4_990, $huf));
        $catalogue->setFeature($version->id, 'automations.max', 10);
        $catalogue->publish($version->id);
    }, Mode::Test);

    $this->artisan('ventpay:seed-vemoa-catalog')->assertFailed();
});

it('nem HUF alapdevizájú meglévő vemoa bérlőnél nem seedel', function () {
    Tenant::query()->create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest', 'default_currency' => 'EUR']);

    $this->artisan('ventpay:seed-vemoa-catalog')->assertFailed();
});

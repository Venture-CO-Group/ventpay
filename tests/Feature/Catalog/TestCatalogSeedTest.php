<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A teszt módú katalógus: a ventMail TEST csomagjai (Free / Pro / Business),
 * devizánként fix, helykitöltő árral — automatikus átváltás nincs. A valódi
 * árazás emberi döntés (HUMAN-QUEUE); éles kapcsolóval a seed nem fut.
 */
function test_catalog_plans(): array
{
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    return app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plans')->orderBy('key')->get(['id', 'key', 'name'])->all(), Mode::Test);
}

it('létrehozza a ventMail bérlőt és a három TEST csomagot', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();

    $plans = test_catalog_plans();

    expect(array_map(fn ($p) => $p->key, $plans))->toBe(['test-business', 'test-free', 'test-pro'])
        ->and(array_map(fn ($p) => $p->name, $plans))->each->toContain('TEST');
});

it('minden csomagnak HUF, EUR és USD ára van, devizánként külön sor', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);

        foreach (DB::table('plans')->pluck('id') as $planId) {
            $version = $catalogue->currentVersion((string) $planId);
            expect($version)->not->toBeNull();

            foreach (['HUF', 'EUR', 'USD'] as $currency) {
                expect($catalogue->priceFor($version->id, $currency, 'month')->currency)->toBe($currency);
            }
        }
    }, Mode::Test);
});

it('a Pro ára devizánként fix, nem átváltott (HUF kitevő 0, EUR/USD 2)', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    $amounts = app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $pro = DB::table('plans')->where('key', 'test-pro')->value('id');
        $version = $catalogue->currentVersion((string) $pro);

        return collect(['HUF', 'EUR', 'USD'])->mapWithKeys(fn ($c) => [$c => $catalogue->priceFor($version->id, $c, 'month')->amount?->amountMinor])->all();
    }, Mode::Test);

    expect($amounts)->toBe(['HUF' => 4_990, 'EUR' => 1_290, 'USD' => 1_490]);
});

it('hiányzó devizában a csomag nem árazható (nem árusítható)', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    app(TenantContext::class)->runFor($tenant->id, function () {
        $pro = DB::table('plans')->where('key', 'test-pro')->value('id');
        $version = app(Catalogue::class)->currentVersion((string) $pro);

        app(Catalogue::class)->priceFor($version->id, 'GBP', 'month');
    }, Mode::Test);
})->throws(InvalidArgumentException::class);

it('idempotens: kétszer futtatva sem lesz több csomag vagy verzió', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();

    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();
    $counts = app(TenantContext::class)->runFor($tenant->id, fn () => [
        DB::table('plans')->count(), DB::table('plan_versions')->count(),
    ], Mode::Test);

    expect(Tenant::query()->where('slug', 'ventmail')->count())->toBe(1)->and($counts)->toBe([3, 3]);
});

it('éles fizetési kapcsolóval nem seedel teszt-katalógust', function () {
    config()->set('ventpay.live.payments', true);

    $this->artisan('ventpay:seed-test-catalog')->assertFailed();

    expect(Tenant::query()->where('slug', 'ventmail')->exists())->toBeFalse();
});

it('a csomagok a ventMail saját funkcióneveit és küldési kvótáját hordozzák', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    $features = app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $free = DB::table('plans')->where('key', 'test-free')->value('id');
        $pro = DB::table('plans')->where('key', 'test-pro')->value('id');

        return [
            $catalogue->featuresFor($catalogue->currentVersion((string) $free)->id),
            $catalogue->featuresFor($catalogue->currentVersion((string) $pro)->id),
        ];
    }, Mode::Test);

    expect(array_keys($features[0]))->toEqualCanonicalizing(['sends_counter', 'journeys', 'custom_domain', 'dedicated_ip', 'inbound_routes', 'validation_bulk'])
        ->and($features[0]['journeys'])->toBe(0)
        ->and($features[1]['journeys'])->toBeNull()
        ->and($features[1]['sends_counter'])->toBe(50_000);
});

it('a valódi ventMail-csomagok a tulajdonos árain, a TEST csomagok mellett (#112)', function () {
    $this->artisan('ventpay:seed-test-catalog')->assertSuccessful();
    $this->artisan('ventpay:seed-ventmail-catalog')->assertSuccessful();
    $this->artisan('ventpay:seed-ventmail-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    [$keys, $prices] = app(TenantContext::class)->runFor($tenant->id, function () {
        $catalogue = app(Catalogue::class);
        $price = fn (string $plan, string $currency) => $catalogue->priceFor(
            $catalogue->currentVersion((string) DB::table('plans')->where('key', $plan)->value('id'))->id, $currency, 'month'
        )->amount?->amountMinor;

        return [
            DB::table('plans')->orderBy('key')->pluck('key')->all(),
            ['pro' => [$price('pro', 'HUF'), $price('pro', 'EUR'), $price('pro', 'USD')],
                'business' => [$price('business', 'HUF'), $price('business', 'EUR'), $price('business', 'USD')],
                'free' => [$price('free', 'HUF'), $price('free', 'EUR'), $price('free', 'USD')]],
        ];
    }, Mode::Test);

    expect($keys)->toBe(['business', 'free', 'pro', 'test-business', 'test-free', 'test-pro'])
        ->and($prices)->toBe([
            'pro' => [5_990, 1_600, 1_800],
            'business' => [8_990, 2_500, 2_900],
            'free' => [0, 0, 0],
        ]);
});

it('a valódi csomagok neve nem TEST', function () {
    $this->artisan('ventpay:seed-ventmail-catalog')->assertSuccessful();
    $tenant = Tenant::query()->where('slug', 'ventmail')->firstOrFail();

    $names = app(TenantContext::class)->runFor($tenant->id, fn () => DB::table('plans')->pluck('name')->all(), Mode::Test);

    expect($names)->each->not->toContain('TEST');
});

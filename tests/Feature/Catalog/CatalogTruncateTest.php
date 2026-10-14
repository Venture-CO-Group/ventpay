<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * A TRUNCATE ACCESS EXCLUSIVE zárat kér, tehát nem fut le, amíg egy másik
 * kapcsolat nyitott tranzakcióban tartja a táblát — a RefreshDatabase-es
 * tesztfájlban ez örök várakozás. Ezért commitol ez a fájl, és takarít maga
 * után.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->owner = DB::connection('pgsql_owner');
    $this->huf = new Currency('HUF', 0);

    $this->tenant = Tenant::create([
        'slug' => 'trunc-'.Str::random(6), 'name' => 'Trunc Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id, Mode::Test);

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    $this->versionId = $version->id;
});

afterEach(function () {
    $this->clearCommittedData();
});

it('a katalógustáblákat a tulajdonos sem üríteni ki', function (string $table) {
    // A sor-triggerek a TRUNCATE-et nem látják, és egy adatmigráció a
    // tulajdonos jogán fut: minden kiadott ár eltűnhetne a futó előfizetések
    // alól úgy, hogy a fagyasztás egyszer sem sül el.
    expect(fn () => $this->owner->statement("truncate table {$table} cascade"))
        ->toThrow(QueryException::class);
})->with(['plan_versions', 'prices', 'price_tiers', 'plan_features']);

it('a kiadott ár a próbálkozás után is megvan', function () {
    try {
        $this->owner->statement('truncate table prices cascade');
    } catch (QueryException) {
        // Ez a várt ág.
    }

    expect($this->owner->table('prices')->where('plan_version_id', $this->versionId)->count())->toBe(1);
});

it('az alkalmazás role a kiadott verziót nem törölheti', function () {
    // A határ, ami számít: kérés-útvonalról nem lehet kitörölni azt a
    // verziót, amin egy futó előfizetés ára áll.
    expect(fn () => DB::table('plan_versions')->where('id', $this->versionId)->delete())
        ->toThrow(QueryException::class);
});

it('a tulajdonos viszont le tudja zárni a tenantot', function () {
    // Máskülönben az első kiadott verzió után egyetlen ügyfél sem léptethető
    // ki, és a fagyasztásból adatmegőrzési csapda lesz (HUMAN-QUEUE #14).
    // The tenant has an audit history, which is kept for the retention
    // period (M6.6c): closing it now is a declared purge.
    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('plan_versions')->where('id', $this->versionId)->count())->toBe(0);
});

it('a sávos árat tartalmazó piszkozat törölhető', function () {
    // A „zárva bukás" javítás ezt törte el: a kaszkád előbb törli az árat, és
    // a sávok triggere a már eltűnt szülőt keresve hibát dobott — egy sávos
    // piszkozatot soha többé nem lehetett volna eldobni.
    $plan = $this->catalogue->createPlan('ventstudio', 'usage-'.Str::random(4), 'Usage');
    $draft = $this->catalogue->draftVersion($plan->id);

    $price = $this->catalogue->addPrice(
        $draft->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
            new Tier(upTo: null, unitAmountMinor: 100),
        ]),
    );

    DB::table('prices')->where('id', $price->id)->delete();

    expect(DB::table('price_tiers')->where('price_id', $price->id)->count())->toBe(0);
});

it('a sávos árat tartalmazó piszkozat verzió is törölhető', function () {
    $plan = $this->catalogue->createPlan('ventstudio', 'usage-'.Str::random(4), 'Usage');
    $draft = $this->catalogue->draftVersion($plan->id);

    $this->catalogue->addPrice(
        $draft->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
            new Tier(upTo: null, unitAmountMinor: 100),
        ]),
    );

    DB::table('plan_versions')->where('id', $draft->id)->delete();

    expect(DB::table('plan_versions')->where('id', $draft->id)->count())->toBe(0);
});

it('sávos árral is le tud zárni egy tenantot a tulajdonos', function () {
    // Az offboarding eddig csak azért működött, mert minden teszt flat árral
    // dolgozott — és a kaszkád sorrendje véletlenül elkerülte a gyerek
    // triggert.
    $plan = $this->catalogue->createPlan('ventstudio', 'usage-'.Str::random(4), 'Usage');
    $version = $this->catalogue->draftVersion($plan->id);

    $this->catalogue->addPrice(
        $version->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
            new Tier(upTo: null, unitAmountMinor: 100),
        ]),
    );
    $this->catalogue->publish($version->id);

    // The tenant has an audit history, which is kept for the retention
    // period (M6.6c): closing it now is a declared purge.
    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('price_tiers')->count())->toBe(0)
        ->and($this->owner->table('plan_versions')->where('id', $version->id)->count())->toBe(0);
});

it('a kiadott ár sávját az alkalmazás nem törölheti, a tulajdonos igen', function () {
    // A szabály kimondva áll a gyerek-triggerben is, nem a kaszkád
    // tüzelési sorrendjén.
    $plan = $this->catalogue->createPlan('ventstudio', 'usage-'.Str::random(4), 'Usage');
    $version = $this->catalogue->draftVersion($plan->id);

    $price = $this->catalogue->addPrice(
        $version->id, $this->huf, 'month', PricingModel::TieredGraduated,
        definition: PriceDefinition::tiered(PricingModel::TieredGraduated, $this->huf, [
            new Tier(upTo: null, unitAmountMinor: 100),
        ]),
    );
    $this->catalogue->publish($version->id);

    expect(fn () => DB::table('price_tiers')->where('price_id', $price->id)->delete())
        ->toThrow(QueryException::class);

    $this->owner->table('price_tiers')->where('price_id', $price->id)->delete();

    expect($this->owner->table('price_tiers')->where('price_id', $price->id)->count())->toBe(0);
});

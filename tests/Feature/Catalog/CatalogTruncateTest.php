<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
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

    $this->context->bind($this->tenant->id);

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
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();

    expect($this->owner->table('plan_versions')->where('id', $this->versionId)->count())->toBe(0);
});

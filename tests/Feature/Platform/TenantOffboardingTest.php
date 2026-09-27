<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, CreatesBillingDocuments::class);

/**
 * M6.6c — a bérlő megszűnése (HUMAN-QUEUE #14, #48, #50). A bérlő törlése
 * kaszkáddal vitte volna a számviteli nyilvántartást — a bizonylatokat, az
 * adódöntéseket, a fiskális sorokat. Most amíg ilyen van, a törlés
 * megtagadva; a kivezetés elveszi a hozzáférést és elfelejti a vevőket.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);
    $this->owner = DB::connection('pgsql_owner');
});

it('számviteli nyilvántartással rendelkező bérlőt az owner sem törölhet', function () {
    $this->createBillingDocument($this->tenant->id, 'HUF');

    expect(fn () => $this->owner->table('tenants')->where('id', $this->tenant->id)->delete())
        ->toThrow(QueryException::class, 'accounting records');
});

it('nyilvántartás nélküli bérlő törölhető', function () {
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->exists())->toBeFalse();
});

it('élő előfizetéssel a kivezetés megtagad, és semmihez nem nyúl', function () {
    $customer = app(Customers::class)->create('Élő Ügyfél')->id;
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'fizetve');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertFailed()
        ->expectsOutputToContain('live subscription');

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->value('offboarded_at'))->toBeNull()
        ->and(DB::table('customers')->where('id', $customer)->value('name'))->toBe('Élő Ügyfél');
});

it('a kivezetés elveszi a hozzáférést, és elfelejti a vevőket', function () {
    $customer = app(Customers::class)->create('Kilépő Ügyfél', 'kilepo@example.test')->id;

    DB::table('service_clients')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'client_id' => 'ventstudio',
        'name' => 'ventStudio', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('webhook_endpoints')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'url' => 'https://ventstudio.example.test/hook',
        'event_names' => '["payment.succeeded"]', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->value('offboarded_at'))->not->toBeNull()
        ->and(DB::table('service_clients')->whereNull('revoked_at')->count())->toBe(0)
        ->and(DB::table('webhook_endpoints')->where('active', true)->count())->toBe(0)
        ->and(DB::table('customers')->where('id', $customer)->value('name'))->toBe('[forgotten]')
        ->and(DB::table('maintenance_runs')->where('command', 'ventpay:offboard-tenant')->count())->toBe(1);
});

it('másodszor futtatva sikeres, és nem ír újra semmit', function () {
    app(Customers::class)->create('Kilépő Ügyfél');

    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])->assertSuccessful();
    $this->artisan('ventpay:offboard-tenant', ['tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('0 customer(s) forgotten');
});

it('a megőrzés utáni purge kimondva átengedi a törlést', function () {
    $this->createBillingDocument($this->tenant->id, 'HUF');

    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");

    try {
        $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    } finally {
        $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");
    }

    expect($this->owner->table('tenants')->where('id', $this->tenant->id)->exists())->toBeFalse();
});

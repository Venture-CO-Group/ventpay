<?php

declare(strict_types=1);

use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * SHOULD #5 (wizard packet 1 review): a `customer_ref`-előtag védelem
 * kiterjesztése minden `findByExternalRef()`-en át elérhető végpontra — egy
 * ELŐTAGGAL rendelkező service client egy MÁSIK app előtagú `customer_ref`-et
 * használva ugyanazt a 404-et kapja, mint egy ismeretlen ügyféllel.
 *
 * ADR 0003 "Előtag-védelem" eddig csak az ÍRÁST (`Customers::create()`)
 * védte; ez a teszt az OLVASÁST méri, úton-útfélen.
 */
beforeEach(function () {
    Queue::fake();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pfx-vis-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    ServiceClient::create([
        'client_id' => 'ventcookie',
        'name' => 'ventCookie',
        'scopes' => ['tokens.read', 'tokens.write', 'usage.write', 'entitlements.read'],
        'customer_ref_prefix' => 'ventcookie',
        'credential_status' => 'active',
    ]);

    // A `ventsign:tenant_1` ügyfél — soha nem a `ventcookie` kliensé — egy
    // SZEMÉLY (member) nevében jön létre, ami az előtag-ellenőrzés alól
    // kívül esik (ugyanúgy, ahogy `DatabaseCustomers::assertPrefixAllowed()`
    // is csak a service client actort nézi).
    $this->foreignCustomer = app(Customers::class)->create('ventSign Kft.', null, 'ventsign:tenant_1')->id;

    $wallet = app(TokenWallets::class)->open($this->foreignCustomer, 'ventsign');
    app(TokenWallets::class)->purchase($wallet->id, 100, 'pkg:starter');

    $this->package = app(TokenPackages::class)->publish(
        app(TokenPackages::class)->create(
            'ventsign',
            'signatures-100',
            '100 aláírás',
            100,
            365,
            'standard',
            Money::of(50_000, new Currency('HUF', 0))
        )->id
    );

    $this->context->forget();
});

function pfx_token(string $tenantId, string $scope): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'ventcookie',
        'tenant_id' => $tenantId,
        'scope' => $scope,
    ]));
}

it('tokens/balance egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.read')])
        ->getJson('/v1/tokens/balance?customer_ref=ventsign:tenant_1&product=ventsign')
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('tokens/consume egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.write'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/tokens/consume', [
        'customer_ref' => 'ventsign:tenant_1',
        'product' => 'ventsign',
        'consumption_key' => 'ck-1',
    ])->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('tokens/purchase egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.write'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/tokens/purchase', [
        'customer_ref' => 'ventsign:tenant_1',
        'product' => 'ventsign',
        'tokens' => 10,
        'reference' => 'pkg:extra',
    ])->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('usage egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'usage.write'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/usage', [
        'customer_ref' => 'ventsign:tenant_1',
        'meter' => 'api_calls',
        'quantity' => 1,
        'occurred_at' => now()->toIso8601String(),
        'reference' => 'usage-1',
    ])->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('token-orders létrehozása egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.write'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/token-orders', [
        'customer_ref' => 'ventsign:tenant_1',
        'package_id' => $this->package->id,
    ])->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('entitlements egy IDEGEN előtagú customer_ref-re 404 customer-not-found', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'entitlements.read')])
        ->getJson('/v1/entitlements?customer_ref=ventsign:tenant_1')
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('token-orders lekérdezése egy IDEGEN ügyfél rendelésére 404 — id-alapú mirror (SHOULD #5)', function () {
    // A rendelést egy SZEMÉLY nevében helyezzük el — a `TokenPackageOrders`
    // alkalmazásszolgáltatás nem actor-függő —, hogy a `ventsign:tenant_1`
    // ügyfél sajátja legyen, a `ventcookie` kliens pedig soha ne hozhassa
    // létre (más előtag).
    $this->context->bind($this->tenant->id);

    $orderId = app(TokenPackageOrders::class)->place(
        $this->foreignCustomer,
        $this->package->id,
        'system',
        (string) Str::uuid(),
    )->sale->document->id;

    $this->context->forget();

    test()->withHeaders(['Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.read')])
        ->getJson("/v1/token-orders/{$orderId}")
        ->assertStatus(404);
});

it('a saját előtaggal visszafelé kompatibilis marad — a tulajdonos app továbbra is látja a sajátját', function () {
    $this->context->bind($this->tenant->id);
    $own = app(Customers::class)->create('ventCookie Kft.', null, 'ventcookie:tenant_9')->id;
    $wallet = app(TokenWallets::class)->open($own, 'ventcookie');
    app(TokenWallets::class)->purchase($wallet->id, 50, 'pkg:own');
    $this->context->forget();

    test()->withHeaders(['Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.read')])
        ->getJson('/v1/tokens/balance?customer_ref=ventcookie:tenant_9&product=ventcookie')
        ->assertOk()
        ->assertJsonPath('balance', 50);
});

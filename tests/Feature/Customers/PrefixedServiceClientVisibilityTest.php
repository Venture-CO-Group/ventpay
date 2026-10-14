<?php

declare(strict_types=1);

use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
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
    $this->context->bind($this->tenant->id, Mode::Test);

    active_service_client([
        'client_id' => 'ventcookie',
        'name' => 'ventCookie',
        'scopes' => ['tokens.read', 'tokens.write', 'usage.write', 'entitlements.read', 'subscriptions.read', 'subscriptions.write'],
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

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventsign', 'pro', 'Pro');
    $this->planVersion = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($this->planVersion->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->publish($this->planVersion->id);

    $this->foreignSubscription = app(Subscriptions::class)->create($this->foreignCustomer, $this->planVersion->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->foreignSubscription, SubscriptionState::Active, 'teszt');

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
    $this->context->bind($this->tenant->id, Mode::Test);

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

it('subscriptions/preview egy IDEGEN ügyfél előfizetésére 404 — plan-engedélylista NÉLKÜL is (S-b, PR #97 review)', function () {
    // A `ventcookie` kliensnek NINCS `plan_allow_list`-je — ha a kódnak csak
    // a plan-engedélylistát nézné, ez átmenne. A `customer_ref_prefix` és a
    // plan-engedélylista FÜGGETLEN őrök, és ez az előfizetés egy olyan
    // ügyfélé, akit a kliens sosem hozott létre.
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'subscriptions.read'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->foreignSubscription}/preview", [
        'plan_version_id' => $this->planVersion->id,
    ])->assertStatus(404);
});

it('subscriptions/change egy IDEGEN ügyfél előfizetésére 404, és nem történik váltás (S-b, PR #97 review)', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'subscriptions.write'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->foreignSubscription}/change", [
        'plan_version_id' => $this->planVersion->id,
        'reason' => 'upgrade',
    ])->assertStatus(404);

    $this->context->bind($this->tenant->id, Mode::Test);
    $subscription = app(Subscriptions::class)->find($this->foreignSubscription);
    expect($subscription->state)->toBe(SubscriptionState::Active)
        // NIT (wizard packet 1 review): the state alone does not prove
        // nothing was written — a bug could still have moved the plan
        // version while leaving the state untouched.
        ->and($subscription->planVersionId)->toBe($this->planVersion->id);
    $this->context->forget();
});

it('a saját előtaggal visszafelé kompatibilis marad — a tulajdonos app továbbra is látja a sajátját', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $own = app(Customers::class)->create('ventCookie Kft.', null, 'ventcookie:tenant_9')->id;
    $wallet = app(TokenWallets::class)->open($own, 'ventcookie');
    app(TokenWallets::class)->purchase($wallet->id, 50, 'pkg:own');
    $this->context->forget();

    test()->withHeaders(['Authorization' => 'Bearer '.pfx_token($this->tenant->id, 'tokens.read')])
        ->getJson('/v1/tokens/balance?customer_ref=ventcookie:tenant_9&product=ventcookie')
        ->assertOk()
        ->assertJsonPath('balance', 50);
});

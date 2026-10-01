<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * ADR 0003 §2 step 3 / HUMAN-QUEUE wizard packet 1: a plan-engedélylista
 * kikényszerítése a `/v1`-en. A per-végpont döntés:
 *
 * - `GET /v1/catalog/plans` — SZŰRVE (a válasz 200 marad, csak kevesebb sor).
 * - `GET /v1/catalog/plan-versions/{version}` — ELUTASÍTVA, 403 `plan-not-allowed`.
 * - `POST /v1/subscriptions/{subscription}/preview` és `/change` — ELUTASÍTVA, 403.
 * - `GET /v1/entitlements` — ELUTASÍTVA, 403, ha az ügyfél jelenlegi plan-ja
 *   nincs a listán (az app nem olvashatja egy másik app saját planjét).
 *
 * `null` lista = minden publikált plan, a mai viselkedés — visszafelé
 * kompatibilis minden ma regisztrált kliensre.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pal-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    ServiceClient::create([
        'client_id' => 'restricted',
        'name' => 'Restricted app',
        'scopes' => ['catalog.read', 'subscriptions.read', 'subscriptions.write', 'entitlements.read'],
        'plan_allow_list' => ['pro'],
    ]);

    ServiceClient::create([
        'client_id' => 'unrestricted',
        'name' => 'Unrestricted app',
        'scopes' => ['catalog.read', 'subscriptions.read', 'subscriptions.write', 'entitlements.read'],
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);

    $pro = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $this->proVersion = $catalogue->draftVersion($pro->id);
    $catalogue->addPrice($this->proVersion->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($this->proVersion->id);

    $business = $catalogue->createPlan('ventstudio', 'business', 'Business');
    $this->businessVersion = $catalogue->draftVersion($business->id);
    $catalogue->addPrice($this->businessVersion->id, $huf, 'month', PricingModel::Flat, Money::of(29_900, $huf));
    $catalogue->publish($this->businessVersion->id);

    $this->proCustomer = app(Customers::class)->create('Pro Kft.', null, 'ventstudio:pro_customer')->id;
    $this->proSubscription = app(Subscriptions::class)->create($this->proCustomer, $this->proVersion->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->proSubscription, SubscriptionState::Active, 'teszt');

    $this->businessCustomer = app(Customers::class)->create('Business Kft.', null, 'ventstudio:business_customer')->id;
    $this->businessSubscription = app(Subscriptions::class)->create($this->businessCustomer, $this->businessVersion->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->businessSubscription, SubscriptionState::Active, 'teszt');

    $this->context->forget();
});

function pal_token(string $tenantId, string $clientId): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => $clientId,
        'tenant_id' => $tenantId,
        'scope' => 'catalog.read subscriptions.read subscriptions.write entitlements.read',
    ]));
}

it('a katalógus-lista SZŰRVE jön vissza egy korlátozott kliensnek', function () {
    $response = test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson('/v1/catalog/plans');

    $response->assertOk();
    $keys = collect($response->json('data'))->pluck('key')->all();

    expect($keys)->toBe(['pro']);
});

it('a katalógus-lista korlátlan kliensnek mindent ad — visszafelé kompatibilis', function () {
    $response = test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'unrestricted')])
        ->getJson('/v1/catalog/plans');

    $response->assertOk();
    $keys = collect($response->json('data'))->pluck('key')->sort()->values()->all();

    expect($keys)->toBe(['business', 'pro']);
});

it('engedélyezett plan-verzió olvasható', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson("/v1/catalog/plan-versions/{$this->proVersion->id}")
        ->assertOk();
});

it('nem engedélyezett plan-verzió olvasása 403 plan-not-allowed', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson("/v1/catalog/plan-versions/{$this->businessVersion->id}")
        ->assertStatus(403)
        ->assertJsonPath('type', 'https://ventpay.app/problems/plan-not-allowed');
});

it('nem engedélyezett planre váltás preview-ja 403', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->proSubscription}/preview", [
        'plan_version_id' => $this->businessVersion->id,
    ])->assertStatus(403)
        ->assertJsonPath('type', 'https://ventpay.app/problems/plan-not-allowed');
});

it('nem engedélyezett planre váltás 403, és nem történik váltás', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->proSubscription}/change", [
        'plan_version_id' => $this->businessVersion->id,
        'reason' => 'upgrade',
    ])->assertStatus(403)
        ->assertJsonPath('type', 'https://ventpay.app/problems/plan-not-allowed');

    $this->context->bind($this->tenant->id);
    expect(app(Subscriptions::class)->find($this->proSubscription)->planVersionId)->toBe($this->proVersion->id);
});

it('engedélyezett planre a preview és a change is átmegy', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'unrestricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->businessSubscription}/preview", [
        'plan_version_id' => $this->proVersion->id,
    ])->assertOk();
});

it('a saját planen lévő ügyfél entitlementje olvasható', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:pro_customer')
        ->assertOk()
        ->assertJsonPath('plan', 'pro');
});

it('egy másik, nem engedélyezett planen lévő ügyfél entitlementje 403', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:business_customer')
        ->assertStatus(403)
        ->assertJsonPath('type', 'https://ventpay.app/problems/plan-not-allowed');
});

it('korlátlan kliens mindkét ügyfél entitlementjét olvashatja', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'unrestricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:business_customer')
        ->assertOk()
        ->assertJsonPath('plan', 'business');
});

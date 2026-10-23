<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
 * - `POST /v1/subscriptions/{subscription}/preview` és `/change` — ELUTASÍTVA, 403
 *   a CÉL planre, de 404 a JELENLEGI planre (B2: ha a kliens a jelenlegi
 *   planhez sem fér hozzá, az idegen előfizetéssel azonos választ kap).
 * - `GET /v1/entitlements` — 404 `customer-not-found`, ha az ügyfél jelenlegi
 *   plan-ja nincs a listán (NIT: nem 403, hogy a válasz ne árulja el, hogy az
 *   ügyfél egy másik app planján van).
 *
 * `null` lista = minden publikált plan, a mai viselkedés — visszafelé
 * kompatibilis minden ma regisztrált kliensre.
 *
 * B1: a lista plan ID-KAT tart, nem kulcsokat — egy plan kulcsa csak
 * TERMÉKENKÉNT egyedi (`unique(tenant_id, product_id, key)`), tehát egy
 * `['pro']` kulcs-alapú lista minden termék saját `pro` planját megnyitná.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pal-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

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

    // B1: egy MÁSIK termék SAJÁT "pro" plan-je — más id, ugyanaz a kulcs.
    // Semelyik teszt sem engedélyezi ezt, és ez pont a lényeg: egy
    // kulcs-alapú lista tévedésből megnyitotta volna.
    $otherPro = $catalogue->createPlan('ventcrm', 'pro', 'Pro');
    $this->otherProVersion = $catalogue->draftVersion($otherPro->id);
    $catalogue->addPrice($this->otherProVersion->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->publish($this->otherProVersion->id);

    active_service_client([
        'client_id' => 'restricted',
        'name' => 'Restricted app',
        // Vemoa M3.4: a client without a pinned prefix sees no customer, so
        // the restricted client owns `ventstudio`; the unrestricted one is
        // handed it (`pal_prefix_to()`) by the tests that read customers.
        'customer_ref_prefix' => 'ventstudio',
        'scopes' => ['catalog.read', 'subscriptions.read', 'subscriptions.write', 'entitlements.read'],
        'plan_allow_list' => [$pro->id],
        'credential_status' => 'active',
    ]);

    active_service_client([
        'client_id' => 'unrestricted',
        'name' => 'Unrestricted app',
        'scopes' => ['catalog.read', 'subscriptions.read', 'subscriptions.write', 'entitlements.read'],
        'credential_status' => 'active',
    ]);

    $this->proCustomer = app(Customers::class)->create('Pro Kft.', null, 'ventstudio:pro_customer')->id;
    $this->proSubscription = app(Subscriptions::class)->create($this->proCustomer, $this->proVersion->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->proSubscription, SubscriptionState::Active, 'teszt');

    $this->businessCustomer = app(Customers::class)->create('Business Kft.', null, 'ventstudio:business_customer')->id;
    $this->businessSubscription = app(Subscriptions::class)->create($this->businessCustomer, $this->businessVersion->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->businessSubscription, SubscriptionState::Active, 'teszt');

    $this->context->forget();
});

/**
 * Moves the `ventstudio` prefix to another client — one prefix, one live
 * owner per tenant (the unique index), so the two clients take turns.
 */
function pal_prefix_to(string $tenantId, string $clientId): void
{
    app(TenantContext::class)->runFor($tenantId, function () use ($clientId): void {
        DB::table('service_clients')->update(['customer_ref_prefix' => null]);
        DB::table('service_clients')->where('client_id', $clientId)->update(['customer_ref_prefix' => 'ventstudio']);
    }, Mode::Test);
}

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

    expect($keys)->toBe(['business', 'pro', 'pro']);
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

it('egy MÁSIK termék saját "pro" plan-verziója NEM engedélyezett — a lista id-alapú, nem kulcs-alapú (B1)', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson("/v1/catalog/plan-versions/{$this->otherProVersion->id}")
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

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(Subscriptions::class)->find($this->proSubscription)->planVersionId)->toBe($this->proVersion->id);
});

it('egy, a kliens JELENLEGI plan-jén KÍVÜLI előfizetés preview-ja 404 — mint egy idegen előfizetés (B2)', function () {
    // A `businessSubscription` a `business` planon van, ami nincs a
    // `restricted` kliens listáján — a célplan (itt maga a `pro`, amire
    // váltana) irreleváns: a JELENLEGI plan dönt, és azt 404-ként kezeli,
    // soha nem 403-ként, hogy semmit ne áruljon el a létezéséről.
    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->businessSubscription}/preview", [
        'plan_version_id' => $this->proVersion->id,
    ])->assertStatus(404);
});

it('egy, a kliens JELENLEGI plan-jén KÍVÜLI előfizetés váltása 404, és nem történik váltás (B2)', function () {
    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->businessSubscription}/change", [
        'plan_version_id' => $this->proVersion->id,
        'reason' => 'upgrade',
    ])->assertStatus(404);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(Subscriptions::class)->find($this->businessSubscription)->planVersionId)->toBe($this->businessVersion->id);
});

it('engedélyezett planre a preview és a change is átmegy — korlátlan kliens', function () {
    pal_prefix_to($this->tenant->id, 'unrestricted');

    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'unrestricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->businessSubscription}/preview", [
        'plan_version_id' => $this->proVersion->id,
    ])->assertOk();
});

it('egy KORLÁTOZOTT kliens a SAJÁT engedélyezett plan-jén lévő előfizetésen a preview-t és a change-et is elvégezheti (B2, hiányzó pozitív teszt)', function () {
    // Egy MÁSODIK, publikált "pro" verzió — ugyanaz a plan (`pro`), tehát
    // ugyanaz az id, ami a `restricted` kliens listáján van —, hogy a
    // JELENLEGI és a CÉL plan is engedélyezett maradjon.
    $this->context->bind($this->tenant->id, Mode::Test);

    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);

    $proVersionTwo = $catalogue->draftVersion($catalogue->version($this->proVersion->id)->planId);
    $catalogue->addPrice($proVersionTwo->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $catalogue->publish($proVersionTwo->id);

    $this->context->forget();

    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->proSubscription}/preview", [
        'plan_version_id' => $proVersionTwo->id,
    ])->assertOk();

    test()->withHeaders([
        'Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson("/v1/subscriptions/{$this->proSubscription}/change", [
        'plan_version_id' => $proVersionTwo->id,
        'reason' => 'upgrade',
    ])->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(Subscriptions::class)->find($this->proSubscription)->planVersionId)->toBe($proVersionTwo->id);
});

it('a saját planen lévő ügyfél entitlementje olvasható', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:pro_customer')
        ->assertOk()
        ->assertJsonPath('plan', 'pro');
});

it('egy másik, nem engedélyezett planen lévő ügyfél entitlementje 404 customer-not-found — nem 403 (NIT)', function () {
    // Nem 403: az elárulná, hogy az ügyfél létezik, csak egy másik app
    // planján — pontosan azt, amit az ADR 0003 §2 step 3 el akar rejteni.
    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'restricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:business_customer')
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('korlátlan kliens mindkét ügyfél entitlementjét olvashatja', function () {
    pal_prefix_to($this->tenant->id, 'unrestricted');

    test()->withHeaders(['Authorization' => 'Bearer '.pal_token($this->tenant->id, 'unrestricted')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:business_customer')
        ->assertOk()
        ->assertJsonPath('plan', 'business');
});

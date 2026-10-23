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
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 15.3: `GET /v1/entitlements?customer_ref=…`.
 *
 * A fogyasztó app ezt minden olyan kérésnél kérdezi, ami korlátot érint —
 * tehát a válasznak gyorsnak, gyorsítótárazhatónak és ELTÁROLHATÓNAK kell
 * lennie. Az utolsó a legfontosabb: ha a ventPay nem érhető el, a fogyasztó
 * app az utolsó ismert válaszból dolgozik, mert egy számlázási kimaradás nem
 * zárhatja ki a fizető ügyfelet a saját adatából.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    active_service_client([
        'customer_ref_prefix' => 'ventstudio', 'client_id' => 'app',
        'name' => 'ventStudio',
        'scopes' => ['entitlements.read'],
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->setFeature($version->id, 'projects', 50);
    $catalogue->publish($version->id);

    $this->customer = app(Customers::class)->create('Teszt Kft.', null, 'ventstudio:tenant_42')->id;

    $subscription = app(Subscriptions::class)->create(
        customerId: $this->customer,
        planVersionId: $version->id,
        currency: 'HUF',
    )->id;

    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'teszt');

    $this->context->forget();
});

function entitlement_token(string $tenantId, string $scope = 'entitlements.read'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'app',
        'tenant_id' => $tenantId,
        'scope' => $scope,
    ]));
}

it('a válasz a spec 15.3 alakja', function () {
    $response = $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42');

    $response->assertOk()
        ->assertJsonStructure(['plan', 'status', 'features', 'access', 'valid_until', 'etag'])
        ->assertJsonPath('plan', 'pro')
        ->assertJsonPath('access', 'full')
        ->assertJsonPath('features.projects', 50);
});

it('az ETag fejlécben is megy — idézőjelek közt', function () {
    // Idézőjel nélkül egyes gyorsítótárak csendben figyelmen kívül hagyják, és
    // a feltételes kérésből teljes kérés lesz.
    $response = $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42');

    $etag = $response->headers->get('ETag');

    expect($etag)->toStartWith('"')
        ->and($etag)->toEndWith('"')
        ->and(trim((string) $etag, '"'))->toBe($response->json('etag'));
});

it('ISMERETLEN hivatkozásra 404 — nem üres jogosultság', function () {
    // A kettő különbözik: a „nincs ilyen ügyfél" a fogyasztó app
    // konfigurációs hibája, a „nincs jogosultsága" egy nem fizető ügyfél.
    $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:nincs')
        ->assertStatus(404)
        ->assertJsonPath('type', 'https://ventpay.app/problems/customer-not-found');
});

it('hivatkozás nélkül nem találgat', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)])
        ->getJson('/v1/entitlements')
        ->assertStatus(422);
});

it('jogosultság nélküli token NEM kérdezheti le', function () {
    $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($this->tenant->id, 'catalog.read')])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertStatus(403);
});

it('MÁSIK bérlő tokenje nem látja ezt az ügyfelet', function () {
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $this->context->bind($beta->id, Mode::Test);
    active_service_client(['customer_ref_prefix' => 'ventstudio', 'client_id' => 'app', 'name' => 'Másik', 'scopes' => ['entitlements.read']]);
    $this->context->forget();

    $this->withHeaders(['Authorization' => 'Bearer '.entitlement_token($beta->id)])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertStatus(404);
});

it('a gyorsítótár-találat GYORS — a fogyasztó app minden kérésnél kérdezi', function () {
    // Spec 15.3: p95 ≤ 50 ms gyorsítótár-találat mellett. Egy CI-futtató nem
    // teljesítménypad, ezért a küszöb nagyvonalú; amit ez a teszt ténylegesen
    // őriz, az a NAGYSÁGREND — ha valaki a gyorsítótárat kikerülve minden
    // kérésre újraszámolna, az itt látszik meg.
    $headers = ['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)];

    // Az első kérés melegíti.
    $this->withHeaders($headers)->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42');

    $durations = [];

    foreach (range(1, 20) as $ignored) {
        $started = hrtime(true);
        $this->withHeaders($headers)->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')->assertOk();
        $durations[] = (hrtime(true) - $started) / 1_000_000;
    }

    sort($durations);
    $p95 = $durations[(int) floor(count($durations) * 0.95) - 1];

    expect($p95)->toBeLessThan(250.0);
});

it('a FELTÉTELES kérés 304-et kap — az ETag így ér valamit', function () {
    // Enélkül az ETag egy fejléc, ami egy körutat kóstál és semmit nem spórol,
    // miközben a route kommentje az ellenkezőjét állítja.
    $headers = ['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)];

    $first = $this->withHeaders($headers)->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42');
    $etag = (string) $first->headers->get('ETag');

    $this->withHeaders($headers + ['If-None-Match' => $etag])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertStatus(304);
});

it('MÁS etaggel viszont teljes választ kap', function () {
    $headers = ['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)];

    $this->withHeaders($headers + ['If-None-Match' => '"elavult"'])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertOk()
        ->assertJsonPath('plan', 'pro');
});

it('a CSILLAG is egyezésnek számít', function () {
    // RFC 9110: `*` bármely meglévő reprezentációra illeszkedik. A gyakorlati
    // haszna az, hogy egy kliens „csak akkor add ide, ha változott" kérést tud
    // küldeni anélkül, hogy tárolná az etaget.
    $headers = ['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)];

    $this->withHeaders($headers + ['If-None-Match' => '*'])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertStatus(304);
});

it('a TÖBBELEMŰ lista bármely tagjára illeszkedik', function () {
    // Egy kliens több eltárolt változatot is felsorolhat; a fejléc
    // vesszős lista, nem egyetlen érték.
    $headers = ['Authorization' => 'Bearer '.entitlement_token($this->tenant->id)];

    $etag = (string) $this->withHeaders($headers)
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->headers->get('ETag');

    $this->withHeaders($headers + ['If-None-Match' => '"régi", '.$etag.', "másik"'])
        ->getJson('/v1/entitlements?customer_ref=ventstudio:tenant_42')
        ->assertStatus(304);
});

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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * ventHub (the customer hub) reads one customer organisation's licences and
 * spend: `GET /v1/customers/{customer}/licences` and `…/spend`.
 *
 * The customer is the caller's OWN reference: a bare ventSSO organisation id
 * gets the caller's prefix (`venthub:org_1`), a full reference is taken as it
 * is — and either way another app's customer, another tenant's customer and a
 * customer that does not exist are the same 404. Amounts are forint, at the
 * MNB rate, converted here: ventHub never converts.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-12-15T10:00:00+01:00'));
    config()->set('ventpay.fx.provider', 'mnb');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'venture', 'name' => 'Venture', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'venthub', 'name' => 'ventHub', 'scopes' => ['customers.read'], 'customer_ref_prefix' => 'venthub']);
    $betaCustomer = app(Customers::class)->create('Beta Org', null, 'venthub:org_beta');

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'venthub', 'name' => 'ventHub', 'scopes' => ['customers.read', 'checkout.write'], 'customer_ref_prefix' => 'venthub']);
    active_service_client(['client_id' => 'ventdocs', 'name' => 'ventDocs', 'scopes' => ['customers.read'], 'customer_ref_prefix' => 'ventdocs']);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $plan = function (string $product, string $key, Money $amount, string $interval = 'month', int $count = 1, PricingModel $model = PricingModel::Flat) use ($catalogue): string {
        $plan = $catalogue->createPlan($product, $key, ucfirst($key));
        $version = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($version->id, $amount->currency, $interval, $model, $amount, intervalCount: $count);

        return $catalogue->publish($version->id)->id;
    };

    $this->customer = app(Customers::class)->create('Acme Kft.', null, 'venthub:org_1')->id;
    $this->other = app(Customers::class)->create('Acme Kft.', null, 'ventdocs:org_1')->id;

    $docs = $plan('ventdocs', 'team', Money::of(1_990, $this->huf), model: PricingModel::PerUnit);
    $sign = $plan('ventsign', 'pro', Money::of(2_500, $this->eur));
    $mail = $plan('ventmail', 'yearly', Money::of(120_000, $this->huf), 'year');
    $free = $plan('ventpost', 'free', Money::of(0, $this->huf));
    $gone = $plan('venturl', 'pro', Money::of(990, $this->huf));

    $this->docs = cust_api_subscribe($this->customer, $docs, 'HUF', quantity: 3);
    cust_api_subscribe($this->customer, $sign, 'EUR', state: SubscriptionState::PastDue);
    cust_api_subscribe($this->customer, $mail, 'HUF', interval: 'year');
    cust_api_subscribe($this->customer, $free, 'HUF', state: SubscriptionState::Trialing);
    cust_api_subscribe($this->customer, $gone, 'HUF', state: SubscriptionState::Canceled);
    // Another app's customer of the same organisation: not ventHub's to see.
    cust_api_subscribe($this->other, $gone, 'HUF');

    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.00000000',
        'quote_date' => '2026-12-14', 'source' => 'mnb', 'fetched_at' => Carbon::now(),
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);

    $this->context->forget();
    $this->betaCustomer = $betaCustomer->id;
});

afterEach(fn () => Carbon::setTestNow());

function cust_api_subscribe(
    string $customerId,
    string $versionId,
    string $currency,
    string $interval = 'month',
    int $quantity = 1,
    SubscriptionState $state = SubscriptionState::Active,
): string {
    $subscriptions = app(Subscriptions::class);
    $subscription = $subscriptions->create(
        customerId: $customerId,
        planVersionId: $versionId,
        currency: $currency,
        interval: $interval,
        trialDays: $state === SubscriptionState::Trialing ? 14 : null,
        quantity: $quantity,
    );

    if ($state === SubscriptionState::Trialing) {
        return $subscription->id;
    }

    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'teszt');

    if ($state !== SubscriptionState::Active) {
        $subscriptions->transition($subscription->id, $state, 'teszt');
    }

    return $subscription->id;
}

function cust_api_get(string $tenantId, string $uri, string $client = 'venthub', string $scope = 'customers.read'): TestResponse
{
    return test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ]))])->getJson($uri);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cust_api_document(string $tenantId, string $customerId, string $currency, int $total, string $finalizedAt, string $status = 'paid', int $credited = 0): void
{
    $subscription = (string) DB::table('subscriptions')->where('customer_id', $customerId)->value('id');

    DB::table('billing_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'subscription_id' => $subscription,
        'customer_id' => $customerId, 'status' => $status, 'currency' => $currency,
        'period_start' => Carbon::parse($finalizedAt), 'period_end' => Carbon::parse($finalizedAt)->addMonth(),
        'subtotal_minor' => $total, 'total_minor' => $total, 'credited_total_minor' => $credited,
        'finalized_at' => $status === 'draft' ? null : Carbon::parse($finalizedAt),
        'voided_at' => $status === 'void' ? Carbon::parse($finalizedAt) : null,
        'written_off_at' => $status === 'uncollectible' ? Carbon::parse($finalizedAt) : null,
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
}

it('a szervezet licenceit adja appkulccsal, forintban, a jogosultságot nem adó előfizetés nélkül', function () {
    $data = collect(cust_api_get($this->tenant->id, '/v1/customers/org_1/licences')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->json('data'))->keyBy('app');

    expect($data->keys()->sort()->values()->all())->toBe(['ventdocs', 'ventmail', 'ventpost', 'ventsign']);

    // Per seat: three seats at 1 990 Ft.
    expect($data['ventdocs'])->toBe([
        'app' => 'ventdocs', 'state' => 'active', 'seats_used' => null, 'seats_total' => 3,
        'monthly_huf' => 5_970, 'kind' => 'paid', 'currency' => 'HUF', 'livemode' => false,
    ]);
    // 25,00 EUR at the MNB's 400: converted here, once.
    expect($data['ventsign']['monthly_huf'])->toBe(10_000)
        ->and($data['ventsign']['state'])->toBe('past_due')
        ->and($data['ventsign']['currency'])->toBe('EUR');
    // A yearly forint price is a twelfth a month.
    expect($data['ventmail']['monthly_huf'])->toBe(10_000);
    // A free plan is included, with no price.
    expect($data['ventpost']['kind'])->toBe('included')
        ->and($data['ventpost']['monthly_huf'])->toBeNull()
        ->and($data['ventpost']['state'])->toBe('trialing');
});

it('a teljes hivatkozást is elfogadja, ha a hívó saját előtagja', function () {
    cust_api_get($this->tenant->id, '/v1/customers/venthub:org_1/licences')
        ->assertOk()
        ->assertJsonCount(4, 'data');
});

it('ismeretlen, idegen előtagú vagy idegen bérlőbeli vevőre 404', function (string $path) {
    cust_api_get($this->tenant->id, $path)
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'customer-not-found'));
})->with([
    'ismeretlen' => '/v1/customers/org_404/licences',
    'idegen előtag' => '/v1/customers/ventdocs:org_1/licences',
    'idegen bérlő' => '/v1/customers/org_beta/licences',
    'ismeretlen, költés' => '/v1/customers/org_404/spend',
    'idegen előtag, költés' => '/v1/customers/ventdocs:org_1/spend',
]);

it('egy értelmezhetetlen azonosító 404 — nem jut el az adatbázisig', function () {
    cust_api_get($this->tenant->id, '/v1/customers/'.rawurlencode('org 1@x').'/licences')->assertNotFound();
});

it('a customers.read scope kell', function () {
    cust_api_get($this->tenant->id, '/v1/customers/org_1/licences', scope: 'checkout.write')->assertForbidden();
    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend', scope: 'checkout.write')->assertForbidden();
});

it('hitelesítés nélkül 401', function () {
    $this->getJson('/v1/customers/org_1/licences')->assertUnauthorized();
});

it('az írás nincs bejegyezve', function () {
    cust_api_get($this->tenant->id, '/v1/customers/org_1/licences');
    $this->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venthub', 'tenant_id' => $this->tenant->id, 'scope' => 'customers.read',
    ]))])->postJson('/v1/customers/org_1/licences')->assertStatus(405);
});

it('a havi költést forintban adja, az utolsó hat hónapra, hiánytalanul', function () {
    $tenant = $this->tenant->id;
    $this->context->bind($tenant, Mode::Test);
    cust_api_document($tenant, $this->customer, 'HUF', 5_970, '2026-12-01T08:00:00Z');
    cust_api_document($tenant, $this->customer, 'HUF', 1_000, '2026-12-03T08:00:00Z', credited: 400);
    cust_api_document($tenant, $this->customer, 'EUR', 2_500, '2026-11-14T08:00:00Z', status: 'open');
    // Budapest's November, not UTC's December.
    cust_api_document($tenant, $this->customer, 'HUF', 300, '2026-10-31T23:30:00Z', status: 'uncollectible');
    // Not spend: a draft, a voided document, one older than the window, another app's customer.
    cust_api_document($tenant, $this->customer, 'HUF', 9_999, '2026-12-02T08:00:00Z', status: 'draft');
    cust_api_document($tenant, $this->customer, 'HUF', 9_999, '2026-12-02T08:00:00Z', status: 'void');
    cust_api_document($tenant, $this->customer, 'HUF', 9_999, '2026-06-01T08:00:00Z');
    cust_api_document($tenant, $this->other, 'HUF', 9_999, '2026-12-02T08:00:00Z');
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '410.00000000',
        'quote_date' => '2026-11-13', 'source' => 'mnb', 'fetched_at' => Carbon::now(),
        'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
    ]);
    $this->context->forget();

    cust_api_get($tenant, '/v1/customers/org_1/spend?months=6')
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson([
            'currency' => 'HUF',
            'fx_source' => 'mnb',
            'data' => [
                ['month' => '2026-07', 'amount_huf' => 0],
                ['month' => '2026-08', 'amount_huf' => 0],
                ['month' => '2026-09', 'amount_huf' => 0],
                ['month' => '2026-10', 'amount_huf' => 0],
                // 25,00 EUR at the rate of the day it was issued (the 13th's 410), and 300 Ft.
                ['month' => '2026-11', 'amount_huf' => 10_550],
                ['month' => '2026-12', 'amount_huf' => 6_570],
            ],
        ]);
});

it('alapból hat hónap; a hónapszám 1 és 24 között', function () {
    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend')->assertOk()->assertJsonCount(6, 'data');
    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend?months=1')->assertOk()->assertJsonPath('data.0.month', '2026-12');
    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend?months=0')->assertStatus(422);
    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend?months=25')->assertStatus(422);
});

it('ha egy összeg nem váltható forintra, 503 — nem egy csendben kisebb szám', function () {
    $tenant = $this->tenant->id;
    $this->context->bind($tenant, Mode::Test);
    cust_api_document($tenant, $this->customer, 'GBP', 1_000, '2026-12-01T08:00:00Z');
    $this->context->forget();

    cust_api_get($tenant, '/v1/customers/org_1/spend')
        ->assertStatus(503)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'fx-unavailable'));
});

it('a forrás nevét mondja: árfolyamforrás nélkül nem mnb', function () {
    config()->set('ventpay.fx.provider', 'null');

    cust_api_get($this->tenant->id, '/v1/customers/org_1/spend')
        ->assertOk()
        ->assertJsonPath('fx_source', 'null');
});

it('a válaszban nincs kártya- vagy szolgáltatói adat', function () {
    $body = cust_api_get($this->tenant->id, '/v1/customers/org_1/licences')->getContent()
        .cust_api_get($this->tenant->id, '/v1/customers/org_1/spend')->getContent();

    expect(psp_leaks((string) $body))->toBe([]);
});

<?php

declare(strict_types=1);

use App\Modules\Billing\Application\BillTenantNow;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\UnknownGatewayObject;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Payments\Infrastructure\GatewayCustomerReferences;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

// The provider customer our own customer is known as: the one the recorded
// customer-creating answer carries (TestCase fakes it), not an invented id.
define('CHECKOUT_CUSTOMER', json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/stripe/customer_created.json'), true, 512, JSON_THROW_ON_ERROR)['id']);

/**
 * Előfizetés a szolgáltató hosztolt kártyaoldalán (HUMAN-QUEUE #119).
 *
 * Az út: `POST /v1/checkout-sessions` → `incomplete` előfizetés és egy oldal
 * → a vevő menti a kártyát → a szolgáltató értesít → VISSZAKÉRDEZÜNK → kártya
 * és mandátum a ventPay-ben → `checkout.completed` → az előfizetés `active`.
 * A kártyát a szolgáltató ügyfelére mentjük, és azt az ügyfelet idézi minden
 * későbbi terhelés — a saját azonosítónk soha.
 */
beforeEach(function () {
    Queue::fake();
    $this->providerFaked = false;
    $this->providerSession = 'open';
    $this->providerSetup = [];
    $this->sessionsCreated = 0;
    Carbon::setTestNow(Carbon::parse('2026-10-13T08:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    config()->set('ventpay.payments.stripe.portal_configuration', 'bpc_Pr0be');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->beta, $this->tenant] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client(['customer_ref_prefix' => 'ventmail', 'client_id' => 'ventmail', 'name' => 'ventMail', 'scopes' => ['checkout.write']]);
    }

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventmail', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(5_990, $huf));
    $this->version = $catalogue->publish($version->id)->id;

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $body
 */
function checkout_request(string $path, array $body, string $tenantId, ?string $key = null, string $scope = 'checkout.write'): TestResponse
{
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'ventmail', 'tenant_id' => $tenantId, 'scope' => $scope,
    ]));

    return test()->withHeaders([
        'Authorization' => 'Bearer '.$token,
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson($path, $body);
}

/**
 * @return array<string, mixed>
 */
function checkout_body(array $overrides = []): array
{
    return $overrides + [
        'customer_ref' => 'ventmail:ws_1',
        'plan_version_id' => test()->version,
        'currency' => 'HUF',
        'success_url' => 'https://ventmail.example.test/billing/ok',
        'cancel_url' => 'https://ventmail.example.test/billing',
        'customer' => ['name' => 'Workspace One', 'email' => 'owner@example.test'],
        'billing' => ['billing_address' => ['country' => 'HU', 'postal_code' => '2162', 'locality' => 'Őrbottyán', 'street_address' => 'Tó utca 1.']],
    ];
}

/**
 * The provider's side of one page: the customer, the session, and — once the
 * customer is done — the saved card. Faked ONCE per test and read from the
 * test's own state, because a second `Http::fake()` does not replace the
 * first: the first matching stub wins, and the session would never move.
 */
function checkout_provider(string $sessionStatus = 'open', array $setup = []): void
{
    test()->providerSession = $sessionStatus;
    test()->providerSetup = $setup;

    if (test()->providerFaked) {
        return;
    }

    test()->providerFaked = true;
    test()->sessionsCreated = 0;

    Http::fake([
        'api.stripe.com/v1/checkout/sessions/*' => fn (Request $request) => Http::response([
            'id' => substr($request->url(), strrpos($request->url(), '/') + 1), 'object' => 'checkout.session', 'mode' => 'setup',
            'status' => test()->providerSession, 'url' => null, 'customer' => test()->providerSetup['customer'] ?? CHECKOUT_CUSTOMER,
            'setup_intent' => test()->providerSession === 'complete' ? 'seti_Pr0be01' : null, 'expires_at' => 1_792_000_000,
            'consent' => test()->providerSetup['consent'] ?? null,
        ]),
        'api.stripe.com/v1/checkout/sessions' => function () {
            $id = test()->sessionsCreated++ === 0 ? 'cs_test_Pr0be01' : 'cs_test_Pr0be0'.test()->sessionsCreated;

            return Http::response([
                'id' => $id, 'object' => 'checkout.session', 'mode' => 'setup', 'status' => 'open',
                'url' => 'https://checkout.stripe.com/c/pay/'.$id, 'customer' => CHECKOUT_CUSTOMER,
                'setup_intent' => null, 'expires_at' => 1_792_000_000,
            ]);
        },
        'api.stripe.com/v1/setup_intents/*' => fn () => Http::response(test()->providerSetup + [
            'id' => 'seti_Pr0be01', 'object' => 'setup_intent', 'status' => 'succeeded', 'usage' => 'off_session',
            'customer' => CHECKOUT_CUSTOMER, 'mandate' => null,
            'payment_method' => ['id' => 'pm_Pr0be01', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']],
        ]),
        'api.stripe.com/v1/billing_portal/sessions' => Http::response(['id' => 'bps_1', 'url' => 'https://billing.stripe.com/p/session/test_1']),
    ]);
}

/**
 * The address a ventPay link in a /v1 answer leads to — followed once, the way
 * a customer's browser would.
 */
function checkout_link_leads_to(string $link, string $providerUrl): void
{
    $prefix = rtrim((string) config('app.url'), '/').'/r/';

    expect($link)->toStartWith($prefix);

    test()->get('/r/'.substr($link, strlen($prefix)))->assertRedirect($providerUrl);
}

function checkout_webhook(string $type, array $object): void
{
    $externalId = 'evt_'.substr(hash('sha256', $type.json_encode($object)), 0, 16);
    $payload = (string) json_encode([
        'id' => $externalId,
        'type' => $type,
        'created' => Carbon::now()->getTimestamp(),
        'data' => ['object' => $object],
    ]);
    $timestamp = Carbon::now()->getTimestamp();

    test()->call('POST', '/webhooks/stripe', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$payload, 'ventpay-test-webhook-signing-value'),
    ], $payload)->assertOk();

    app(GatewayEventProcessor::class)->process((string) DB::table('gateway_events')->where('external_event_id', $externalId)->value('id'));
}

it('a checkout incomplete előfizetést és egy oldalt ad — a szolgáltató ügyfelére, egyszer létrehozva', function () {
    checkout_provider();

    $response = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.url', 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01')
        ->assertJsonPath('data.subscription_state', 'incomplete')
        ->assertJsonPath('data.billing_missing', []);

    // v1.33.0, additive: ventPay's own link beside the provider's `url`, which
    // keeps its value exactly as before.
    checkout_link_leads_to($response->json('data.hosted_url'), 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('gateway_customers')->count())->toBe(1)
        ->and(DB::table('gateway_customers')->value('gateway_reference'))->toBe(CHECKOUT_CUSTOMER)
        ->and(DB::table('checkout_sessions')->value('gateway_reference'))->toBe('cs_test_Pr0be01')
        ->and(app(Customers::class)->billingCountry((string) $response->json('data.customer_id')))->toBe('HU')
        // Whose page and whose customer this is, for the notifications that
        // come back naming nothing else.
        ->and(DB::table('gateway_object_owners')->orderBy('object_kind')->pluck('object_kind')->all())->toBe(['checkout_session', 'customer']);

    // The page's address is handed out once and never kept.
    expect(json_encode(DB::table('checkout_sessions')->first()))->not->toContain('checkout.stripe.com');

    // A second checkout for the same customer reuses the provider customer.
    $this->context->forget();
    $this->context->bind($this->tenant->id, Mode::Test);
    $subscriptionId = (string) $response->json('data.subscription_id');
    app(Subscriptions::class)->transition($subscriptionId, SubscriptionState::IncompleteExpired, 'teszt: lejárt');
    $this->context->forget();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions') && $request['customer'] === CHECKOUT_CUSTOMER);
});

it('a kártya mentése után — a webhookot visszakérdezve — a kártya, a mandátum és az aktív előfizetés megvan', function () {
    checkout_provider();
    $started = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    $checkout = app(Checkouts::class)->find((string) $started['id']);

    expect($checkout?->status->value)->toBe('complete')
        ->and(DB::table('payment_methods')->value('gateway_token'))->toBe('pm_Pr0be01')
        ->and(DB::table('payment_methods')->value('last_four'))->toBe('4242')
        ->and(DB::table('mandates')->count())->toBe(1)
        ->and(DB::table('mandates')->value('text_version'))->toBe('hosted-card-setup-2026-10')
        ->and(app(Payments::class)->usablePaymentMethodFor((string) $started['customer_id']))->toBe($checkout?->paymentMethodId)
        ->and(DB::table('outbox_events')->where('name', 'checkout.completed')->count())->toBe(1);

    $this->context->forget();
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(app(Subscriptions::class)->find((string) $started['subscription_id'])->state)->toBe(SubscriptionState::Active);

    // The page's second notification — the saved card itself — changes
    // nothing: one card, one mandate.
    checkout_webhook('setup_intent.succeeded', ['id' => 'seti_Pr0be01', 'object' => 'setup_intent', 'customer' => CHECKOUT_CUSTOMER]);

    expect(DB::table('payment_methods')->count())->toBe(1)
        ->and(DB::table('mandates')->count())->toBe(1);
});

it('előre fizetésnél a kártya megerősítése után azonnal számláz — nem a következő órás futásig vár', function (string $timing, int $queued) {
    // Tulajdonosi döntés (2026-10-13, #119 (a)): az első periódus a
    // checkoutkor fizetendő. Az aktiválás után a bérlő számlázási futása
    // rögtön sorba kerül; utólagos módban nincs mit előre számlázni.
    config(['ventpay.billing.timing' => $timing]);
    Queue::fake();

    checkout_provider();
    $started = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->forget();
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(app(Subscriptions::class)->find((string) $started['subscription_id'])->state)->toBe(SubscriptionState::Active);

    Queue::assertPushed(BillTenantNow::class, $queued);

    if ($queued > 0) {
        Queue::assertPushed(BillTenantNow::class, fn (BillTenantNow $job): bool => $job->tenantId === test()->tenant->id);
    }
})->with([
    'advance' => ['advance', 1],
    'arrears' => ['arrears', 0],
]);

it('céges vevőnél a cégnév a vevő neve, az adószám a számlázási profilon — belföldön a magyar adószám', function () {
    // Tulajdonosi döntés (2026-10-13, #119 (b)): a checkout átviszi a
    // cégnevet és az adószámot, ha van.
    checkout_provider();

    $body = checkout_body(['customer_ref' => 'ventmail:ws_b2b']);
    $body['billing'] += ['company_name' => 'Példa Kft.', 'tax_number' => '12345678-2-13', 'eu_vat_number' => 'HU12345678'];

    $started = checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertCreated()->json('data');

    $this->context->bind($this->tenant->id, Mode::Test);
    $customers = app(Customers::class);
    $customerId = (string) $started['customer_id'];

    expect($customers->find($customerId)->name)->toBe('Példa Kft.')
        ->and($customers->billingTaxIdentity($customerId)?->kind)->toBe('tax_number')
        ->and($customers->billingTaxIdentity($customerId)?->value)->toBe('12345678-2-13')
        ->and(DB::table('tax_identities')->where('customer_id', $customerId)->pluck('kind')->sort()->values()->all())->toBe(['eu_vat', 'tax_number'])
        ->and($started['billing_missing'])->toBe([]);
});

it('külföldi céges vevőnél a közösségi adószám a profilon', function () {
    checkout_provider();

    $body = checkout_body(['customer_ref' => 'ventmail:ws_de']);
    $body['billing'] = ['billing_address' => ['country' => 'DE', 'postal_code' => '10115', 'locality' => 'Berlin', 'street_address' => 'Unter den Linden 1'],
        'company_name' => 'Beispiel GmbH', 'tax_number' => '27/123/45678', 'eu_vat_number' => 'DE123456789'];

    $started = checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertCreated()->json('data');

    $this->context->bind($this->tenant->id, Mode::Test);
    $identity = app(Customers::class)->billingTaxIdentity((string) $started['customer_id']);

    expect($identity?->kind)->toBe('eu_vat')
        ->and($identity?->value)->toBe('DE123456789')
        ->and($identity?->country)->toBe('DE');
});

it('cégnév adószám nélkül: a checkout elindul, és a hiányt jelzi', function () {
    checkout_provider();

    $noTax = checkout_body(['customer_ref' => 'ventmail:ws_notax']);
    $noTax['billing'] += ['company_name' => 'Adószám Nélküli Kft.'];

    expect(checkout_request('/v1/checkout-sessions', $noTax, $this->tenant->id, 'key-notax')->assertCreated()->json('data.billing_missing'))->toBe(['tax_number']);
});

it('magyar cég csak közösségi adószámmal: a hiányzó magyar adószámot jelzi', function () {
    checkout_provider();

    $body = checkout_body(['customer_ref' => 'ventmail:ws_hu_vat']);
    $body['billing'] += ['company_name' => 'Példa Kft.', 'eu_vat_number' => 'HU12345678'];

    expect(checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertCreated()->json('data.billing_missing'))->toBe(['tax_number']);
});

it('meglévő céges vevő adószám nélküli profilja a checkoutból megkapja az adószámot', function () {
    checkout_provider();

    $this->context->bind($this->tenant->id, Mode::Test);
    $customers = app(Customers::class);
    $customer = $customers->create('Példa Kft.', null, 'ventmail:ws_known');
    $address = $customers->setBillingAddress($customer->id, 'HU', '2162', 'Őrbottyán', 'Tó utca 1.');
    $customers->setBillingProfile($customer->id, 'HUF', $address);
    $this->context->forget();

    $body = checkout_body(['customer_ref' => 'ventmail:ws_known']);
    $body['billing'] += ['company_name' => 'Példa Kft.', 'tax_number' => '12345678-2-13'];

    $started = checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertCreated()->json('data');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect($customers->billingTaxIdentity($customer->id)?->value)->toBe('12345678-2-13')
        ->and($customers->billingAddress($customer->id)?->city)->toBe('Őrbottyán')
        ->and($started['billing_missing'])->toBe([]);
});

it('magánszemély nevű meglévő vevőre nem tesz céges adószámot', function () {
    checkout_provider();

    $this->context->bind($this->tenant->id, Mode::Test);
    $customers = app(Customers::class);
    $customer = $customers->create('Kovács Anna', null, 'ventmail:ws_person');
    $address = $customers->setBillingAddress($customer->id, 'HU', '2162', 'Őrbottyán', 'Tó utca 1.');
    $customers->setBillingProfile($customer->id, 'HUF', $address);
    $this->context->forget();

    $body = checkout_body(['customer_ref' => 'ventmail:ws_person']);
    $body['billing'] += ['company_name' => 'Példa Kft.', 'tax_number' => '12345678-2-13'];

    $started = checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertCreated()->json('data');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect($customers->billingTaxIdentity($customer->id))->toBeNull()
        ->and($started['billing_missing'])->toBe(['tax_number']);
});

it('a hibás formájú magyar adószámot elutasítja, mielőtt bármit írna', function () {
    $body = checkout_body(['customer_ref' => 'ventmail:ws_badhu']);
    $body['billing'] += ['company_name' => 'Példa Kft.', 'tax_number' => '1234'];

    checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertStatus(422);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(Customers::class)->findByExternalRef('ventmail:ws_badhu'))->toBeNull();
});

it('a hibás közösségi adószámot elutasítja', function () {
    $body = checkout_body(['customer_ref' => 'ventmail:ws_bad']);
    $body['billing'] += ['eu_vat_number' => 'nem adószám'];

    checkout_request('/v1/checkout-sessions', $body, $this->tenant->id)->assertStatus(422);
});

it('beállított ÁSZF-címmel az oldal az ÁSZF elfogadását kéri, verzióval — és a visszakérdezett elfogadást rögzíti', function () {
    config(['ventpay.payments.terms.url' => 'https://pay.ventureco.app/aszf/1.0']);
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['consent_collection']['terms_of_service'] === 'required'
        && str_contains((string) $request['custom_text']['submit']['message'], 'Terms of Service (version 1.0)')
        && str_contains((string) $request['custom_text']['terms_of_service_acceptance']['message'], '(https://pay.ventureco.app/aszf/1.0) (version 1.0)'));

    checkout_provider('complete', ['consent' => ['terms_of_service' => 'accepted']]);
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('mandates')->value('text_version'))->toBe('hosted-card-setup-2026-10d')
        ->and(DB::table('audit_logs')->where('action', 'checkout.completed')->value('changes'))->toContain('"terms_version": "1.0"');
});

it('a bérlő SAJÁT ÁSZF-je a globális helyett: az ő címe, verziója és a magyar elfogadó mondat (D5, 2026-10-26)', function () {
    config(['ventpay.payments.terms.url' => 'https://pay.ventureco.app/aszf/1.0']);
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'alpha', '--url' => 'https://alpha.example.test/aszf', '--terms-version' => '2026-10-26'])
        ->assertSuccessful();
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['consent_collection']['terms_of_service'] === 'required'
        && $request['custom_text']['terms_of_service_acceptance']['message']
            === 'Elfogadom az [Általános Szerződési Feltételeket](https://alpha.example.test/aszf) (2026-10-26 verzió). Kérem a szolgáltatás azonnali megkezdését, és tudomásul veszem, hogy ha 14 napon belül elállok, az addig teljesített szolgáltatás arányos díját megfizetem.'
        && str_contains((string) $request['custom_text']['submit']['message'], 'Általános Szerződési Feltételeiben (2026-10-26 verzió)')
        && ! str_contains((string) $request['custom_text']['terms_of_service_acceptance']['message'], 'ventureco.app'));

    checkout_provider('complete', ['consent' => ['terms_of_service' => 'accepted']]);
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('mandates')->value('text_version'))->toBe('hosted-card-setup-2026-10c')
        ->and(DB::table('mandates')->value('text'))->toContain('(2026-10-26 verzió)')
        ->and(DB::table('audit_logs')->where('action', 'checkout.completed')->value('changes'))->toContain('"terms_version": "2026-10-26"');
});

it('a mandátum és az audit azt az ÁSZF-verziót mondja, amit az oldal mutatott — nem a közben átállítottat', function () {
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'alpha', '--url' => 'https://alpha.example.test/aszf', '--terms-version' => 'v1'])->assertSuccessful();
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    // While the page is open, the tenant publishes new terms.
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'alpha', '--url' => 'https://alpha.example.test/aszf-2', '--terms-version' => 'v2'])->assertSuccessful();

    checkout_provider('complete', ['consent' => ['terms_of_service' => 'accepted']]);
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('mandates')->value('text'))->toContain('(v1 verzió)')->not->toContain('v2')
        ->and(DB::table('audit_logs')->where('action', 'checkout.completed')->value('changes'))->toContain('"terms_version": "v1"');
});

it('a bérlő saját elfogadó mondata, ha megadta — a :url és a :version helyére a sajátja kerül', function () {
    $this->artisan('ventpay:set-tenant-terms', [
        'tenant' => 'alpha', '--url' => 'https://alpha.example.test/aszf', '--terms-version' => 'v3',
        '--text' => 'Elfogadom az [ÁSZF-et](:url), :version.',
    ])->assertSuccessful();
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['custom_text']['terms_of_service_acceptance']['message'] === 'Elfogadom az [ÁSZF-et](https://alpha.example.test/aszf), v3.');
});

it('a másik bérlő ÁSZF-je nem szivárog át: a béta saját beállítása nélkül a globálisat kapja', function () {
    config(['ventpay.payments.terms.url' => 'https://pay.ventureco.app/aszf/1.0']);
    $this->artisan('ventpay:set-tenant-terms', ['tenant' => 'beta', '--url' => 'https://beta.example.test/aszf', '--terms-version' => '1'])
        ->assertSuccessful();
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && str_contains((string) $request['custom_text']['terms_of_service_acceptance']['message'], '(https://pay.ventureco.app/aszf/1.0) (version 1.0)'));
});

it('ÁSZF nélkül a mandátum nem hivatkozik ÁSZF-verzióra', function () {
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && ! str_contains((string) $request['custom_text']['submit']['message'], 'version'));

    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('mandates')->value('text_version'))->toBe('hosted-card-setup-2026-10');
});

it('egy vevőnek módonként egy szolgáltatói ügyfele van — a teszt módú nem él tovább élesben', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $customer = app(Customers::class)->create('Vevő', null, 'ventmail:ws_7')->id;
    $references = app(GatewayCustomerReferences::class);
    $gateway = app(GatewayFactory::class)->make();

    expect($references->for($customer, $gateway))->toBe(CHECKOUT_CUSTOMER)
        ->and($references->for($customer, $gateway))->toBe(CHECKOUT_CUSTOMER)
        ->and($references->customerOf(CHECKOUT_CUSTOMER))->toBe($customer);

    Http::assertSentCount(1);

    // Go-live: the live world has an account of its own (ADR 0004 §11), and
    // the test-mode customer does not exist there — neither quoted nor
    // recognised, the row is not even visible.
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe', 'livemode' => true,
        'external_account_id' => 'acct_Pr0beLive', 'credential_source' => 'env', 'display_name' => 'Éles',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->context->bind($this->tenant->id, Mode::Live);

    expect($references->customerOf(CHECKOUT_CUSTOMER))->toBeNull();
});

it('egy másik szolgáltatói ügyfélre mentett kártyát nem tesz a vevőre', function () {
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    checkout_provider('complete', ['customer' => 'cus_SomebodyElse']);
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => app(Checkouts::class)->syncFromProvider('cs_test_Pr0be01', GatewayObjectKind::CheckoutSession))
        ->toThrow(GatewayContradiction::class);

    expect(DB::table('payment_methods')->count())->toBe(0)
        ->and(DB::table('checkout_sessions')->value('status'))->toBe('open');
});

it('a lejárt oldal lejárt checkout, kártya és aktiválás nélkül', function () {
    checkout_provider();
    $started = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    checkout_provider('expired');
    checkout_webhook('checkout.session.expired', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('checkout_sessions')->value('status'))->toBe('expired')
        ->and(DB::table('payment_methods')->count())->toBe(0)
        ->and(app(Subscriptions::class)->find((string) $started['subscription_id'])->state)->toBe(SubscriptionState::Incomplete);
});

it('ismeretlen szolgáltatói ügyfél kártyamentését nem tulajdonítja senkinek', function () {
    checkout_provider('open', ['customer' => 'cus_Stranger']);
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => app(Checkouts::class)->syncFromProvider('seti_Pr0be01', GatewayObjectKind::SetupIntent))
        ->toThrow(UnknownGatewayObject::class);
});

it('futó előfizetés mellé nem indít másodikat: 409', function () {
    checkout_provider();
    $started = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');
    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)
        ->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'subscription-already-held'));

    expect($started['subscription_id'])->toBeString();
});

it('másik termékre futó előfizetés mellett is indít és aktivál — termékenként egy fut (ventHub, 2026-12-27)', function () {
    checkout_provider();
    $first = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');
    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();

    $this->context->bind($this->tenant->id, Mode::Test);
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $version = $catalogue->draftVersion($catalogue->createPlan('venttask', 'pro', 'Pro')->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(2_990, $huf));
    $task = $catalogue->publish($version->id)->id;
    $this->context->forget();

    checkout_provider();
    $second = checkout_request('/v1/checkout-sessions', checkout_body(['plan_version_id' => $task]), $this->tenant->id)
        ->assertCreated()->json('data');
    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be02', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();

    $this->context->bind($this->tenant->id, Mode::Test);
    $subscriptions = app(Subscriptions::class);

    expect($subscriptions->find((string) $first['subscription_id'])->state)->toBe(SubscriptionState::Active)
        ->and($subscriptions->find((string) $second['subscription_id'])->state)->toBe(SubscriptionState::Active);
});

it('a kérés hibáit a fogyasztó app nyelvén mondja: nincs ár, nincs név, nincs scope, nincs kulcs', function () {
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['currency' => 'EUR']), $this->tenant->id)
        ->assertStatus(422);
    checkout_request('/v1/checkout-sessions', checkout_body(['customer_ref' => 'ventmail:ws_2', 'customer' => []]), $this->tenant->id)
        ->assertStatus(422);
    checkout_request('/v1/checkout-sessions', checkout_body(['success_url' => 'http://ventmail.example.test/ok']), $this->tenant->id)
        ->assertStatus(422);
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id, scope: 'tokens.read')
        ->assertStatus(403);

    $token = 'dev.'.base64_encode((string) json_encode(['aud' => 'ventpay', 'azp' => 'ventmail', 'tenant_id' => $this->tenant->id, 'scope' => 'checkout.write']));
    $this->flushHeaders()->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/v1/checkout-sessions', checkout_body())->assertStatus(400);
});

it('a kártyacsere-oldal csak a saját bérlő vevőjének nyílik', function () {
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();
    checkout_request('/v1/billing-portal-sessions', ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'], $this->tenant->id)
        ->assertCreated()
        ->assertJsonPath('data.url', 'https://billing.stripe.com/p/session/test_1')
        ->assertJsonPath('data.hosted_url', fn (string $url): bool => str_starts_with($url, rtrim((string) config('app.url'), '/').'/r/'));

    checkout_request('/v1/billing-portal-sessions', ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'], $this->beta->id)
        ->assertNotFound();
});

it('hosztolt oldal nélküli gatewayen a checkout nem indul', function () {
    config()->set('ventpay.payments.driver', 'null');
    $this->context->bind($this->tenant->id, Mode::Test);
    $customer = app(Customers::class)->create('Null Vevő', null, 'ventmail:ws_9')->id;

    expect(fn () => app(Checkouts::class)->start($customer, 'https://a.example.test', 'https://a.example.test', 'subscription:x', 'k-1'))
        ->toThrow(UnsupportedCapability::class);
});

it('két nyitott oldalból csak a későbbi aktivál — a korábbit az új checkout leváltja (két futó előfizetés két terhelés)', function () {
    checkout_provider();
    $first = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');
    $second = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    $this->context->bind($this->tenant->id, Mode::Test);
    $subscriptions = app(Subscriptions::class);

    expect($subscriptions->find((string) $first['subscription_id'])->state)->toBe(SubscriptionState::IncompleteExpired);

    // The customer goes back and finishes the FIRST page.
    checkout_provider('complete');
    $this->context->forget();
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id, Mode::Test);

    expect($subscriptions->find((string) $first['subscription_id'])->state)->toBe(SubscriptionState::IncompleteExpired)
        ->and($subscriptions->find((string) $second['subscription_id'])->state)->toBe(SubscriptionState::Incomplete);

    // Then the second one: that is the subscription that runs.
    $this->context->forget();
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be02', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id, Mode::Test);

    $running = array_filter(
        $subscriptions->forCustomer((string) $second['customer_id']),
        fn ($s): bool => $s->state === SubscriptionState::Active,
    );

    expect(array_values(array_map(fn ($s) => $s->id, $running)))->toBe([$second['subscription_id']]);
});

it('ha a szolgáltató nem válaszolt, ugyanazzal a kulccsal az ELSŐ oldal készül el — nem egy második előfizetés', function () {
    $this->providerFaked = true;
    $calls = 0;
    Http::fake(['api.stripe.com/v1/checkout/sessions' => function () use (&$calls) {
        return ++$calls === 1
            ? Http::response('<html>bad gateway</html>', 502)
            : Http::response([
                'id' => 'cs_test_Pr0be01', 'object' => 'checkout.session', 'mode' => 'setup', 'status' => 'open',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01', 'customer' => CHECKOUT_CUSTOMER,
                'setup_intent' => null, 'expires_at' => 1_792_000_000,
            ]);
    }]);

    $key = (string) Str::uuid();
    expect(checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id, $key)->status())->toBeGreaterThanOrEqual(500);

    $retried = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id, $key);

    $retried->assertCreated()->assertJsonPath('data.url', 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01');
    checkout_link_leads_to($retried->json('data.hosted_url'), 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(DB::table('subscriptions')->count())->toBe(1)
        ->and(DB::table('checkout_sessions')->count())->toBe(1)
        ->and(DB::table('checkout_sessions')->value('gateway_reference'))->toBe('cs_test_Pr0be01')
        ->and(DB::table('gateway_object_owners')->where('object_kind', 'checkout_session')->count())->toBe(1);

    // And the page's address never reaches the idempotency store.
    expect(json_encode(DB::table('idempotency_keys')->get()))->not->toContain('checkout.stripe.com');
});

it('prefixelt szolgáltatás-kliens más app vevőjére nem indít checkoutot, és nem is hozza létre', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('service_clients')->where('client_id', 'ventmail')->update(['customer_ref_prefix' => 'ventmail']);
    app(Customers::class)->create('ventSign vevő', null, 'ventsign:cust-1');
    $this->context->forget();
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['customer_ref' => 'ventsign:cust-1']), $this->tenant->id)
        ->assertStatus(422);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('customers')->where('external_ref', 'ventsign:cust-1')->count())->toBe(1);
});

it('a checkout-link élettartama a szolgáltatói oldal lejárata — utána 410', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_792_000_000 - 3600));
    checkout_provider();

    $link = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated()->json('data.hosted_url');
    $path = '/r/'.substr($link, strlen(rtrim((string) config('app.url'), '/').'/r/'));

    Carbon::setTestNow(Carbon::createFromTimestamp(1_792_000_000 - 60));
    $this->get($path)->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_Pr0be01');

    Carbon::setTestNow(Carbon::createFromTimestamp(1_792_000_000 + 60));
    $this->get($path)->assertStatus(410);

    Carbon::setTestNow();
});

it('a kártyacsere-link élettartama beállítható, alapból öt perc — utána 410', function () {
    Carbon::setTestNow(Carbon::createFromTimestamp(1_791_000_000));
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    expect(config('ventpay.payments.portal_link_minutes'))->toBe(5);

    $body = ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'];
    $link = checkout_request('/v1/billing-portal-sessions', $body, $this->tenant->id)->assertCreated()->json('data.hosted_url');
    $path = '/r/'.substr($link, strlen(rtrim((string) config('app.url'), '/').'/r/'));

    Carbon::setTestNow(Carbon::createFromTimestamp(1_791_000_000 + 4 * 60));
    $this->get($path)->assertRedirect('https://billing.stripe.com/p/session/test_1');

    Carbon::setTestNow(Carbon::createFromTimestamp(1_791_000_000 + 6 * 60));
    $this->get($path)->assertStatus(410);

    config(['ventpay.payments.portal_link_minutes' => 30]);
    Carbon::setTestNow(Carbon::createFromTimestamp(1_791_000_000));
    $longer = checkout_request('/v1/billing-portal-sessions', $body, $this->tenant->id)->assertCreated()->json('data.hosted_url');

    Carbon::setTestNow(Carbon::createFromTimestamp(1_791_000_000 + 20 * 60));
    $this->get('/r/'.substr($longer, strlen(rtrim((string) config('app.url'), '/').'/r/')))->assertRedirect('https://billing.stripe.com/p/session/test_1');

    Carbon::setTestNow();
});

it('a /v1 válasz alakja csak bővült — a régi kulcsok ugyanabban a sorrendben és értékkel, az új kulcsok a végén', function () {
    checkout_provider();

    $data = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated()->json('data');

    expect(array_keys($data))->toBe(['id', 'status', 'url', 'expires_at', 'customer_id', 'subscription_id', 'subscription_state', 'billing_missing', 'quantity', 'hosted_url']);
});

/**
 * A published plan version priced per seat, 2 000 HUF a month.
 */
function checkout_per_seat_version(?PricingModel $model = null, ?PriceDefinition $definition = null): string
{
    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventmail', 'team-'.Str::random(6), 'Team');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, $huf, 'month', $model ?? PricingModel::PerUnit,
        $definition === null ? Money::of(2_000, $huf) : null, $definition,
    );

    return $catalogue->publish($version->id)->id;
}

it('a checkout `quantity`-je a férőhelyszám — hiányában egy', function () {
    checkout_provider();
    $this->context->bind($this->tenant->id, Mode::Test);
    $team = checkout_per_seat_version();
    $this->context->forget();

    $seats = checkout_request('/v1/checkout-sessions', checkout_body(['plan_version_id' => $team, 'quantity' => 7]), $this->tenant->id);

    $seats->assertCreated()->assertJsonPath('data.quantity', 7);

    $this->context->bind($this->tenant->id, Mode::Test);
    $subscriptionId = $seats->json('data.subscription_id');

    expect(DB::table('subscription_items')->where('subscription_id', $subscriptionId)->value('quantity'))->toBe(7)
        ->and(DB::table('subscription_phases')->where('subscription_id', $subscriptionId)->value('quantity'))->toBe(7);
    $this->context->forget();
});

it('a checkout `quantity` nélkül egy férőhely — a régi viselkedés', function () {
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)
        ->assertCreated()
        ->assertJsonPath('data.quantity', 1);
});

it('a checkout `quantity`-jét validálja: egész, legalább egy, a konfigurált plafonig', function (mixed $quantity) {
    checkout_provider();
    config(['ventpay.billing.max_seat_quantity' => 100]);

    checkout_request('/v1/checkout-sessions', checkout_body(['quantity' => $quantity]), $this->tenant->id)->assertStatus(422);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('customers')->count())->toBe(0)->and(DB::table('subscriptions')->count())->toBe(0);
})->with([0, -1, 1.5, 'x', 101]);

it('flat áron a több férőhely 422 quantity-not-applicable — és semmi nem íródik', function () {
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['quantity' => 2]), $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'quantity-not-applicable'));

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('customers')->count())->toBe(0)
        ->and(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('checkout_sessions')->count())->toBe(0);
});

it('a sávos ár fölötti mennyiség 422 quantity-above-price-tiers', function () {
    checkout_provider();
    $this->context->bind($this->tenant->id, Mode::Test);
    $capped = checkout_per_seat_version(PricingModel::TieredGraduated, PriceDefinition::tiered(PricingModel::TieredGraduated, new Currency('HUF', 0), [
        new Tier(upTo: 10, unitAmountMinor: 100),
    ]));
    $this->context->forget();

    checkout_request('/v1/checkout-sessions', checkout_body(['plan_version_id' => $capped, 'quantity' => 11]), $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'quantity-above-price-tiers'));

    checkout_request('/v1/checkout-sessions', checkout_body(['plan_version_id' => $capped, 'quantity' => 10]), $this->tenant->id)->assertCreated();
});

it('a hosztolt link nem kerül az idempotencia-tárba — se checkoutnál, se portálnál; a szolgáltatói cím sem', function () {
    checkout_provider();

    $checkout = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();
    $portal = checkout_request('/v1/billing-portal-sessions', ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'], $this->tenant->id)->assertCreated();

    $this->context->bind($this->tenant->id, Mode::Test);
    $stored = json_encode(DB::table('idempotency_keys')->get());

    foreach ([$checkout->json('data.hosted_url'), $portal->json('data.hosted_url')] as $link) {
        expect($stored)->not->toContain(substr($link, strrpos($link, '/') + 1));
    }

    expect($stored)->not->toContain('/r/')->and($stored)->not->toContain('stripe.com');
});

it('a kártyacsere-link a vevőhöz kötött, nem egy kitalált azonosítóhoz', function () {
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();
    $this->context->bind($this->tenant->id, Mode::Test);
    $customerId = (string) DB::table('customers')->value('id');
    $this->context->forget();

    checkout_request('/v1/billing-portal-sessions', ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'], $this->tenant->id)->assertCreated();

    expect(DB::table('payment_action_links')->where('payment_id', $customerId)->count())->toBe(1);
});

/*
 * ventHub (the customer hub, `https://ventureco.app`) starts a checkout for a
 * ventSSO organisation: it names the customer by the bare organisation id, and
 * its return addresses must be ones the tenant allowed.
 */
function checkout_allow_origins(string $tenantId, array $origins): void
{
    test()->context->bind($tenantId, Mode::Test);

    app(TenantReturnOrigins::class)->add(array_map(fn (string $origin): ReturnOrigin => ReturnOrigin::parse($origin), $origins));

    test()->context->forget();
}

it('a bérlő engedélyezett visszatérési originjei mellett a success_url és a cancel_url csak azokra mutathat', function (string $field, string $url) {
    checkout_allow_origins($this->tenant->id, ['https://ventmail.example.test']);
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body([$field => $url]), $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('customers')->count())->toBe(0);
})->with([
    'idegen host' => ['success_url', 'https://evil.example.test/ok'],
    'aldomain nem ugyanaz az origin' => ['cancel_url', 'https://x.ventmail.example.test/billing'],
    'más port' => ['success_url', 'https://ventmail.example.test:8443/ok'],
    'userinfo' => ['success_url', 'https://ventmail.example.test@evil.example.test/ok'],
]);

it('engedélyezett originre a checkout elindul', function () {
    checkout_allow_origins($this->tenant->id, ['https://ventmail.example.test']);
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();
});

it('a bérlő üres listája mellett a régi viselkedés: bármely https cím', function () {
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['success_url' => 'https://anything.example.test/ok']), $this->tenant->id)
        ->assertCreated();
});

it('előtag nélküli customer_ref a hívó SAJÁT előtagját kapja — ventHub a ventSSO-szervezet azonosítóját küldi', function () {
    checkout_provider();

    $response = checkout_request('/v1/checkout-sessions', checkout_body(['customer_ref' => 'org_01HXYZ']), $this->tenant->id)
        ->assertCreated();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(Customers::class)->externalRefOf((string) $response->json('data.customer_id')))->toBe('ventmail:org_01HXYZ');
});

it('bekapcsolt MNB-fallback mellett a devizaár nélküli kérés 201 és a fázison rögzít; kikapcsoltan 422', function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.00', 'quote_date' => '2026-10-13',
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['currency' => 'EUR']), $this->tenant->id)
        ->assertStatus(422);

    $this->context->bind($this->tenant->id, Mode::Test);
    app(TenantSettings::class)->setFxFallbackEnabled(true);
    $this->context->forget();

    checkout_request('/v1/checkout-sessions', checkout_body(['currency' => 'EUR']), $this->tenant->id)
        ->assertCreated();

    $this->context->bind($this->tenant->id, Mode::Test);
    $phase = DB::table('subscription_phases')->first();

    // 5 990 Ft / 400 = 14.975 EUR → 14.98 (half up)
    expect($phase->price_source)->toBe('fx_derived')->and((int) $phase->price_amount_minor)->toBe(1_498);
});

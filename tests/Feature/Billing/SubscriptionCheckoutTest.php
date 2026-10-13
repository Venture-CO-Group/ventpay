<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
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
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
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
        $this->context->bind($tenant->id);
        active_service_client(['client_id' => 'ventmail', 'name' => 'ventMail', 'scopes' => ['checkout.write']]);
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
            'status' => test()->providerSession, 'url' => null, 'customer' => test()->providerSetup['customer'] ?? 'cus_Pr0beCustomer01',
            'setup_intent' => test()->providerSession === 'complete' ? 'seti_Pr0be01' : null, 'expires_at' => 1_792_000_000,
        ]),
        'api.stripe.com/v1/checkout/sessions' => function () {
            $id = test()->sessionsCreated++ === 0 ? 'cs_test_Pr0be01' : 'cs_test_Pr0be0'.test()->sessionsCreated;

            return Http::response([
                'id' => $id, 'object' => 'checkout.session', 'mode' => 'setup', 'status' => 'open',
                'url' => 'https://checkout.stripe.com/c/pay/'.$id, 'customer' => 'cus_Pr0beCustomer01',
                'setup_intent' => null, 'expires_at' => 1_792_000_000,
            ]);
        },
        'api.stripe.com/v1/setup_intents/*' => fn () => Http::response(test()->providerSetup + [
            'id' => 'seti_Pr0be01', 'object' => 'setup_intent', 'status' => 'succeeded', 'usage' => 'off_session',
            'customer' => 'cus_Pr0beCustomer01', 'mandate' => null,
            'payment_method' => ['id' => 'pm_Pr0be01', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242']],
        ]),
        'api.stripe.com/v1/billing_portal/sessions' => Http::response(['id' => 'bps_1', 'url' => 'https://billing.stripe.com/p/session/test_1']),
    ]);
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

    $this->context->bind($this->tenant->id);

    expect(DB::table('gateway_customers')->count())->toBe(1)
        ->and(DB::table('gateway_customers')->value('gateway_reference'))->toBe('cus_Pr0beCustomer01')
        ->and(DB::table('checkout_sessions')->value('gateway_reference'))->toBe('cs_test_Pr0be01')
        ->and(app(Customers::class)->billingCountry((string) $response->json('data.customer_id')))->toBe('HU')
        // Whose page and whose customer this is, for the notifications that
        // come back naming nothing else.
        ->and(DB::table('gateway_object_owners')->orderBy('object_kind')->pluck('object_kind')->all())->toBe(['checkout_session', 'customer']);

    // The page's address is handed out once and never kept.
    expect(json_encode(DB::table('checkout_sessions')->first()))->not->toContain('checkout.stripe.com');

    // A second checkout for the same customer reuses the provider customer.
    $this->context->forget();
    $this->context->bind($this->tenant->id);
    $subscriptionId = (string) $response->json('data.subscription_id');
    app(Subscriptions::class)->transition($subscriptionId, SubscriptionState::IncompleteExpired, 'teszt: lejárt');
    $this->context->forget();

    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions') && $request['customer'] === 'cus_Pr0beCustomer01');
});

it('a kártya mentése után — a webhookot visszakérdezve — a kártya, a mandátum és az aktív előfizetés megvan', function () {
    checkout_provider();
    $started = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    checkout_provider('complete');
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);

    $this->context->bind($this->tenant->id);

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
    $this->context->bind($this->tenant->id);

    expect(app(Subscriptions::class)->find((string) $started['subscription_id'])->state)->toBe(SubscriptionState::Active);

    // The page's second notification — the saved card itself — changes
    // nothing: one card, one mandate.
    checkout_webhook('setup_intent.succeeded', ['id' => 'seti_Pr0be01', 'object' => 'setup_intent', 'customer' => 'cus_Pr0beCustomer01']);

    expect(DB::table('payment_methods')->count())->toBe(1)
        ->and(DB::table('mandates')->count())->toBe(1);
});

it('egy vevőnek módonként egy szolgáltatói ügyfele van — a teszt módú nem él tovább élesben', function () {
    $this->context->bind($this->tenant->id);
    $customer = app(Customers::class)->create('Vevő', null, 'ventmail:ws_7')->id;
    $references = app(GatewayCustomerReferences::class);
    $gateway = app(GatewayFactory::class)->make();

    expect($references->for($customer, $gateway))->toBe('cus_Pr0beCustomer01')
        ->and($references->for($customer, $gateway))->toBe('cus_Pr0beCustomer01')
        ->and($references->customerOf('cus_Pr0beCustomer01'))->toBe($customer);

    Http::assertSentCount(1);

    // Go-live: the same account, now live. The test-mode customer does not
    // exist for the live key, so it is neither quoted nor recognised.
    DB::table('gateway_accounts')->update(['livemode' => true]);

    expect($references->customerOf('cus_Pr0beCustomer01'))->toBeNull();
});

it('egy másik szolgáltatói ügyfélre mentett kártyát nem tesz a vevőre', function () {
    checkout_provider();
    checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->assertCreated();

    checkout_provider('complete', ['customer' => 'cus_SomebodyElse']);
    $this->context->bind($this->tenant->id);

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

    $this->context->bind($this->tenant->id);

    expect(DB::table('checkout_sessions')->value('status'))->toBe('expired')
        ->and(DB::table('payment_methods')->count())->toBe(0)
        ->and(app(Subscriptions::class)->find((string) $started['subscription_id'])->state)->toBe(SubscriptionState::Incomplete);
});

it('ismeretlen szolgáltatói ügyfél kártyamentését nem tulajdonítja senkinek', function () {
    checkout_provider('open', ['customer' => 'cus_Stranger']);
    $this->context->bind($this->tenant->id);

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
        ->assertJsonPath('data.url', 'https://billing.stripe.com/p/session/test_1');

    checkout_request('/v1/billing-portal-sessions', ['customer_ref' => 'ventmail:ws_1', 'return_url' => 'https://ventmail.example.test/billing'], $this->beta->id)
        ->assertNotFound();
});

it('hosztolt oldal nélküli gatewayen a checkout nem indul', function () {
    config()->set('ventpay.payments.driver', 'null');
    $this->context->bind($this->tenant->id);
    $customer = app(Customers::class)->create('Null Vevő', null, 'ventmail:ws_9')->id;

    expect(fn () => app(Checkouts::class)->start($customer, 'https://a.example.test', 'https://a.example.test', 'subscription:x', 'k-1'))
        ->toThrow(UnsupportedCapability::class);
});

it('két nyitott oldalból csak a későbbi aktivál — a korábbit az új checkout leváltja (két futó előfizetés két terhelés)', function () {
    checkout_provider();
    $first = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');
    $second = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id)->json('data');

    $this->context->bind($this->tenant->id);
    $subscriptions = app(Subscriptions::class);

    expect($subscriptions->find((string) $first['subscription_id'])->state)->toBe(SubscriptionState::IncompleteExpired);

    // The customer goes back and finishes the FIRST page.
    checkout_provider('complete');
    $this->context->forget();
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be01', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id);

    expect($subscriptions->find((string) $first['subscription_id'])->state)->toBe(SubscriptionState::IncompleteExpired)
        ->and($subscriptions->find((string) $second['subscription_id'])->state)->toBe(SubscriptionState::Incomplete);

    // Then the second one: that is the subscription that runs.
    $this->context->forget();
    checkout_webhook('checkout.session.completed', ['id' => 'cs_test_Pr0be02', 'object' => 'checkout.session']);
    app(RelayOutbox::class)->handle();
    $this->context->bind($this->tenant->id);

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
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01', 'customer' => 'cus_Pr0beCustomer01',
                'setup_intent' => null, 'expires_at' => 1_792_000_000,
            ]);
    }]);

    $key = (string) Str::uuid();
    expect(checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id, $key)->status())->toBeGreaterThanOrEqual(500);

    $retried = checkout_request('/v1/checkout-sessions', checkout_body(), $this->tenant->id, $key);

    $retried->assertCreated()->assertJsonPath('data.url', 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01');

    $this->context->bind($this->tenant->id);

    expect(DB::table('subscriptions')->count())->toBe(1)
        ->and(DB::table('checkout_sessions')->count())->toBe(1)
        ->and(DB::table('checkout_sessions')->value('gateway_reference'))->toBe('cs_test_Pr0be01')
        ->and(DB::table('gateway_object_owners')->where('object_kind', 'checkout_session')->count())->toBe(1);

    // And the page's address never reaches the idempotency store.
    expect(json_encode(DB::table('idempotency_keys')->get()))->not->toContain('checkout.stripe.com');
});

it('prefixelt szolgáltatás-kliens más app vevőjére nem indít checkoutot, és nem is hozza létre', function () {
    $this->context->bind($this->tenant->id);
    DB::table('service_clients')->where('client_id', 'ventmail')->update(['customer_ref_prefix' => 'ventmail']);
    app(Customers::class)->create('ventSign vevő', null, 'ventsign:cust-1');
    $this->context->forget();
    checkout_provider();

    checkout_request('/v1/checkout-sessions', checkout_body(['customer_ref' => 'ventsign:cust-1']), $this->tenant->id)
        ->assertStatus(422);

    $this->context->bind($this->tenant->id);
    expect(DB::table('subscriptions')->count())->toBe(0)
        ->and(DB::table('customers')->where('external_ref', 'ventsign:cust-1')->count())->toBe(1);
});

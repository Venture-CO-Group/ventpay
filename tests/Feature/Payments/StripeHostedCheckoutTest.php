<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A Stripe adapter hosztolt kártyaoldala (HUMAN-QUEUE #119): ügyfél, setup
 * módú Checkout, a kártyamentés visszakérdezése, kártyacsere-oldal.
 *
 * A kártya a szolgáltató oldalán marad (SAQ-A) — ezek a tesztek azt mérik,
 * hogy amit küldünk, az a mi szándékunk (setup mód, a SZOLGÁLTATÓ ügyfele,
 * a mi checkout-azonosítónk), és amit visszaolvasunk, azt nem hisszük el
 * vakon (másik objektum, nem setup mód, nem off-session mentés).
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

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

    $this->gateway = app(StripeGateway::class);
});

/**
 * @return array<string, mixed>
 */
function hosted_session(array $overrides = []): array
{
    return $overrides + [
        'id' => 'cs_test_Pr0be01',
        'object' => 'checkout.session',
        'mode' => 'setup',
        'status' => 'open',
        'url' => 'https://checkout.stripe.com/c/pay/cs_test_Pr0be01',
        'customer' => 'cus_Pr0beCustomer01',
        'setup_intent' => null,
        'expires_at' => 1_792_000_000,
    ];
}

/**
 * @return array<string, mixed>
 */
function hosted_setup(array $overrides = []): array
{
    return $overrides + [
        'id' => 'seti_Pr0be01',
        'object' => 'setup_intent',
        'status' => 'succeeded',
        'usage' => 'off_session',
        'customer' => 'cus_Pr0beCustomer01',
        'mandate' => null,
        'payment_method' => [
            'id' => 'pm_Pr0be01',
            'object' => 'payment_method',
            'type' => 'card',
            'card' => ['brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2034, 'country' => 'DE'],
        ],
    ];
}

it('az ügyfelet a mi azonosítónkkal címkézve hozza létre, és a szolgáltató cus_ hivatkozását adja vissza', function () {
    $reference = $this->gateway->createCustomer(new GatewayCustomerRequest('9f6d1c1e-0000-4000-8000-000000000001', 'vevo@example.test', 'customer:x:test'));

    // The reference is whatever the recorded customer-creating answer carries (TestCase fakes it).
    expect($reference)->toBe(json_decode((string) file_get_contents(base_path('tests/Fixtures/stripe/customer_created.json')), true)['id']);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.stripe.com/v1/customers'
        && $request['metadata']['ventpay_customer'] === '9f6d1c1e-0000-4000-8000-000000000001'
        && $request['email'] === 'vevo@example.test'
        && $request->hasHeader('Idempotency-Key'));
});

it('a Checkout setup módú, kártyás, a SZOLGÁLTATÓ ügyfelére szól, és a mi checkoutunkat viszi', function () {
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(hosted_session())]);

    $result = $this->gateway->createCheckoutSession(new CheckoutSessionRequest(
        customerReference: 'cus_Pr0beCustomer01',
        successUrl: 'https://app.example.test/ok',
        cancelUrl: 'https://app.example.test/cancel',
        checkoutId: 'chk-1',
        idempotencyKey: 'checkout:chk-1',
        consentText: 'Hozzájárulok.',
    ));

    expect($result->status)->toBe(CheckoutStatus::Open)
        ->and($result->url)->toBe('https://checkout.stripe.com/c/pay/cs_test_Pr0be01')
        ->and($result->customerReference)->toBe('cus_Pr0beCustomer01')
        ->and($result->expiresAt?->getTimestamp())->toBe(1_792_000_000);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['mode'] === 'setup'
        && $request['customer'] === 'cus_Pr0beCustomer01'
        && $request['payment_method_types'] === ['card']
        && $request['client_reference_id'] === 'chk-1'
        && $request['setup_intent_data']['metadata']['ventpay_checkout'] === 'chk-1'
        && $request['custom_text']['submit']['message'] === 'Hozzájárulok.'
        && ! isset($request['consent_collection'])
        && ! isset($request['line_items']));
});

it('ÁSZF-szöveggel a Checkout az ÁSZF elfogadását is megköveteli, a mi szövegünkkel', function () {
    // HUMAN-QUEUE #113/#119 (f): a Stripe saját mondata a „feltételeinkre"
    // hivatkozik — az elfogadásuk itt, a gomb előtt, kifejezetten történik.
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(hosted_session())]);

    $this->gateway->createCheckoutSession(new CheckoutSessionRequest(
        customerReference: 'cus_Pr0beCustomer01',
        successUrl: 'https://app.example.test/ok',
        cancelUrl: 'https://app.example.test/cancel',
        checkoutId: 'chk-1',
        idempotencyKey: 'checkout:chk-1',
        consentText: 'Hozzájárulok.',
        termsText: 'Elfogadom az [ÁSZF-et](https://example.test/aszf).',
    ));

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/checkout/sessions')
        && $request['consent_collection']['terms_of_service'] === 'required'
        && $request['custom_text']['terms_of_service_acceptance']['message'] === 'Elfogadom az [ÁSZF-et](https://example.test/aszf).'
        && $request['custom_text']['submit']['message'] === 'Hozzájárulok.');
});

it('a saját ügyfél-azonosítónkat SOHA nem küldi oda, ahol a szolgáltatóé áll', function () {
    expect(fn () => $this->gateway->createCheckoutSession(new CheckoutSessionRequest(
        customerReference: '9f6d1c1e-0000-4000-8000-000000000001',
        successUrl: 'https://app.example.test/ok',
        cancelUrl: 'https://app.example.test/cancel',
        checkoutId: 'chk-1',
        idempotencyKey: 'checkout:chk-1',
        consentText: 'Hozzájárulok.',
    )))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('a szolgáltató elutasítása hívás-hiba, nem egy URL nélküli „siker"', function () {
    Http::fake(['api.stripe.com/v1/checkout/sessions' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing']], 400)]);

    expect(fn () => $this->gateway->createCheckoutSession(new CheckoutSessionRequest(
        customerReference: 'cus_Pr0beCustomer01',
        successUrl: 'https://app.example.test/ok',
        cancelUrl: 'https://app.example.test/cancel',
        checkoutId: 'chk-1',
        idempotencyKey: 'checkout:chk-1',
        consentText: 'Hozzájárulok.',
    )))->toThrow(GatewayCallFailed::class);
});

it('a checkout visszakérdezése a kész oldalt és a benne mentett kártyát adja', function () {
    Http::fake(['api.stripe.com/v1/checkout/sessions/*' => Http::response(hosted_session(['status' => 'complete', 'url' => null, 'setup_intent' => 'seti_Pr0be01']))]);

    $result = $this->gateway->findCheckoutSession('cs_test_Pr0be01');

    expect($result?->status)->toBe(CheckoutStatus::Complete)
        ->and($result?->setupReference)->toBe('seti_Pr0be01')
        ->and($result?->url)->toBeNull();
});

it('nem setup módú oldalt nem olvas checkoutnak, és másik objektumról szóló választ nem fogad el', function () {
    Http::fake(['api.stripe.com/v1/checkout/sessions/*' => Http::sequence()
        ->push(hosted_session(['mode' => 'payment']))
        ->push(hosted_session(['id' => 'cs_test_Other'])),
    ]);

    expect($this->gateway->findCheckoutSession('cs_test_Pr0be01'))->toBeNull()
        ->and(fn () => $this->gateway->findCheckoutSession('cs_test_Pr0be01'))->toThrow(GatewayContradiction::class);
});

it('a kártyamentésből a márka, az utolsó négy és (D1) a lejárat jön át — semmi más', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::response(hosted_setup())]);

    $setup = $this->gateway->findSetup('seti_Pr0be01');

    expect($setup?->usable())->toBeTrue()
        ->and($setup?->paymentMethodToken)->toBe('pm_Pr0be01')
        ->and($setup?->brand)->toBe('visa')
        ->and($setup?->lastFour)->toBe('4242')
        ->and($setup?->customerReference)->toBe('cus_Pr0beCustomer01')
        ->and($setup?->expMonth)->toBe(12)
        ->and($setup?->expYear)->toBe(2034);

    Http::assertSent(fn (Request $request): bool => str_contains(urldecode($request->url()), 'expand[0]=payment_method'));
});

it('a kártya kibocsátó országa bizonyítékként átjön — csak két nagybetűs kód (#107 a)', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::sequence()
        ->push(hosted_setup())
        ->push(hosted_setup(['payment_method' => ['id' => 'pm_X', 'object' => 'payment_method', 'type' => 'card', 'card' => ['brand' => 'visa', 'last4' => '4242', 'country' => 'Germany']]])),
    ]);

    expect($this->gateway->findSetup('seti_Pr0be01')?->country)->toBe('DE')
        ->and($this->gateway->findSetup('seti_Pr0be01')?->country)->toBeNull();
});

it('a csak egyszeri, on-session mentett kártya nem használható megújításra', function () {
    Http::fake(['api.stripe.com/v1/setup_intents/*' => Http::sequence()
        ->push(hosted_setup(['usage' => 'on_session']))
        ->push(hosted_setup(['status' => 'requires_payment_method', 'payment_method' => null]))
        // Not a card: the card page offers what the account switched on, and
        // every charge here asks for `card`.
        ->push(hosted_setup(['payment_method' => ['id' => 'pm_Blik01', 'object' => 'payment_method', 'type' => 'blik']]))
        // Not expanded: a bare id says nothing about its kind.
        ->push(hosted_setup(['payment_method' => 'pm_Bare01'])),
    ]);

    foreach (range(1, 4) as $ignored) {
        expect($this->gateway->findSetup('seti_Pr0be01')?->usable())->toBeFalse();
    }
});

it('a kártyacsere-oldal csak kártyacserét enged, és a beállított konfigurációt használja', function () {
    config()->set('ventpay.payments.stripe.portal_configuration', 'bpc_Pr0be');
    Http::fake(['api.stripe.com/v1/billing_portal/sessions' => Http::response(['id' => 'bps_1', 'url' => 'https://billing.stripe.com/p/session/test_1'])]);

    $url = $this->gateway->createPortalSession('cus_Pr0beCustomer01', 'https://app.example.test/billing', 'portal:1');

    expect($url)->toBe('https://billing.stripe.com/p/session/test_1');

    Http::assertSent(fn (Request $request): bool => $request['customer'] === 'cus_Pr0beCustomer01'
        && $request['flow_data']['type'] === 'payment_method_update'
        && $request['flow_data']['after_completion']['redirect']['return_url'] === 'https://app.example.test/billing'
        && $request['configuration'] === 'bpc_Pr0be');
});

it('kártyára szűkített konfiguráció nélkül a kártyacsere-oldal nem nyílik — a fiók alap-portálja többet enged', function () {
    config()->set('ventpay.payments.stripe.portal_configuration', '');

    expect(fn () => $this->gateway->createPortalSession('cus_Pr0beCustomer01', 'https://app.example.test/billing', 'portal:1'))
        ->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('az éles világ a SAJÁT kártyacsere-konfigurációját használja, a teszt világét soha', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.live_secret', 'rk_'.'live_placeholder');
    config()->set('ventpay.payments.stripe.portal_configuration', 'bpc_TestW0rld');
    config()->set('ventpay.payments.stripe.live_portal_configuration', 'bpc_LiveW0rld');

    $context = app(TenantContext::class);
    $context->bind($this->tenant->id, Mode::Live);
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => true,
        'credential_source' => 'env',
        'display_name' => 'Alpha live',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Http::fake(['api.stripe.com/v1/billing_portal/sessions' => Http::response(['id' => 'bps_2', 'url' => 'https://billing.stripe.com/p/session/live_1'])]);

    app(StripeGateway::class)->createPortalSession('cus_Pr0beCustomer01', 'https://app.example.test/billing', 'portal:live:1');

    Http::assertSent(fn (Request $request): bool => $request['configuration'] === 'bpc_LiveW0rld');

    // And the test world keeps its own, side by side.
    $context->bind($this->tenant->id, Mode::Test);
    Http::fake(['api.stripe.com/v1/billing_portal/sessions' => Http::response(['id' => 'bps_3', 'url' => 'https://billing.stripe.com/p/session/test_2'])]);
    app(StripeGateway::class)->createPortalSession('cus_Pr0beCustomer01', 'https://app.example.test/billing', 'portal:test:2');

    Http::assertSent(fn (Request $request): bool => $request['configuration'] === 'bpc_TestW0rld');
});

it('az éles világ saját konfiguráció nélkül nem nyit kártyacsere-oldalt — a teszt világé nem helyettesíti', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.live_secret', 'rk_'.'live_placeholder');
    config()->set('ventpay.payments.stripe.portal_configuration', 'bpc_TestW0rld');
    config()->set('ventpay.payments.stripe.live_portal_configuration', '');
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    Http::fake();

    expect(fn () => app(StripeGateway::class)->createPortalSession('cus_Pr0beCustomer01', 'https://app.example.test/billing', 'portal:live:2'))
        ->toThrow(RuntimeException::class, 'STRIPE_LIVE_PORTAL_CONFIGURATION');

    Http::assertNothingSent();
});

it('MIT-nél csak a szolgáltató SAJÁT mandátumát idézi', function () {
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_Pr0be', 'object' => 'payment_intent', 'status' => 'succeeded', 'amount' => 3_100_000, 'currency' => 'huf',
    ])]);

    foreach (['mandate_1Pr0be' => true, '0f0e0d0c-0000-4000-8000-000000000001' => false] as $mandate => $quoted) {
        $this->gateway->confirmOffSession(new OffSessionRequest(
            amount: Money::of(31_000, new Currency('HUF', 0)),
            customerReference: 'cus_Pr0beCustomer01',
            paymentMethodToken: 'pm_Pr0be01',
            mandateReference: $mandate,
            idempotencyKey: 'renewal-'.$mandate,
        ));

        Http::assertSent(fn (Request $request): bool => $request['payment_method'] === 'pm_Pr0be01'
            && ($quoted ? ($request['mandate'] ?? null) === $mandate : ! isset($request['mandate'])));
    }
});

it('a kártyamentés eseménye az ügyfelét nevezi meg kapcsolódó hivatkozásként — a bérlő megtalálásához', function () {
    $event = $this->gateway->parseEvent((string) json_encode([
        'id' => 'evt_1', 'type' => 'setup_intent.succeeded', 'created' => 1_792_000_000,
        'data' => ['object' => ['id' => 'seti_Pr0be01', 'object' => 'setup_intent', 'customer' => 'cus_Pr0beCustomer01']],
    ]));

    expect($event->objectReference)->toBe('seti_Pr0be01')
        ->and($event->relatedReference)->toBe('cus_Pr0beCustomer01');
});

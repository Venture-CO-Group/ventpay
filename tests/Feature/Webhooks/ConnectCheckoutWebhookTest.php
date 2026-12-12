<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V4a (ADR 0012 2., 7., 11., 12.3): a vendég a merchant fiókján nyitott
 * Stripe Checkouton fizet (direct charge, `Stripe-Account` fejléc). A Connect-
 * esemény csak trigger: a Checkout a merchant fiókjáról van visszakérdezve, és
 * csak a ventPay SAJÁT tárolt Checkout-azonosítóján át található meg — a
 * metadata soha nem kulcs (B1). A fiók, a világ és az összeg egyezik, vagy
 * semmi nem változik. Főkönyvi tétel nincs.
 *
 * Az esemény- és Checkout-fixture-ök a dokumentációból valók a #150-ig
 * (tests/Fixtures/stripe/connect/README.md).
 */

const MC_SIGNING = 'ventpay-test-connect-signing-value';

const MC_MANDATE = 'A szalon a foglalás maradékát és a lemondási díjat erről a kártyáról terhelheti, alkalmanként legfeljebb 50 000 Ft-ig.';

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    config()->set('ventpay.payments.stripe.connect_webhook_secret', MC_SIGNING);

    $this->tenant = Tenant::create(['slug' => 'checkout-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->account = 'acct_1CheckoutAlpha001';
    $this->session = 'cs_test_a1MerchantAlpha0001';
    $this->readBack = null;
    $this->checkoutUrl = null;

    Http::fake(function (Request $request) {
        $url = $request->url();

        if ($request->method() === 'POST' && str_ends_with($url, '/v1/accounts')) {
            return Http::response(mc_fixture('account_created', ['id' => test()->account, 'charges_enabled' => true]));
        }

        if ($request->method() === 'POST' && str_ends_with($url, '/v1/checkout/sessions')) {
            return Http::response(mc_fixture('checkout_session_created', [
                'id' => test()->session,
                'url' => test()->checkoutUrl ?? 'https://checkout.stripe.com/c/pay/'.test()->session,
            ]));
        }

        if ($request->method() === 'GET' && str_contains($url, '/v1/checkout/sessions/')) {
            return test()->readBack === null ? Http::response(['error' => ['type' => 'api_error']], 500) : Http::response(test()->readBack);
        }

        return null;
    });

    $this->merchant = app(Merchants::class)->create(new MerchantDraft(
        externalRef: 'vemoa:salon-1', legalForm: LegalForm::Company, legalName: 'Próba Szalon Kft.',
        displayName: 'Próba Szalon', email: 'salon@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    ));
    DB::table('merchants')->where('id', $this->merchant->id)->update(['status' => 'active', 'charges_enabled' => true]);

    $this->guest = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1');

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mc_fixture(string $name, array $overrides = []): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return array_replace($decoded, $overrides);
}

function mc_read_back(string $fixture, array $overrides = []): void
{
    $body = mc_fixture($fixture, ['id' => test()->session] + $overrides);

    if (is_array($body['custom_text']['submit'] ?? null) && ($body['custom_text']['submit']['message'] ?? null) === 'PLACEHOLDER') {
        $body['custom_text']['submit']['message'] = MC_MANDATE;
    }

    test()->readBack = $body;
}

function mc_as_tenant(callable $read): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

function mc_start(bool $save = false): string
{
    return mc_as_tenant(function () use ($save) {
        $huf = app(Currencies::class)->get('HUF');

        return app(MerchantCheckouts::class)->start(new MerchantCheckoutStart(
            merchantId: test()->merchant->id,
            customerId: test()->guest->id,
            purpose: MerchantPaymentPurpose::Deposit,
            amount: Money::of(12000, $huf),
            description: 'Foglaló — hajvágás',
            successUrl: 'https://vemoa.test/booking/1/paid',
            cancelUrl: 'https://vemoa.test/booking/1',
            externalRef: 'booking_1',
            mandateOffer: $save ? new MandateOffer('salon-2026-12', MC_MANDATE, [MerchantPaymentPurpose::Balance, MerchantPaymentPurpose::Pass], Money::of(50000, $huf)) : null,
        ))->payment->id;
    });
}

function mc_event(string $type, ?string $account = null, ?string $session = null, array $object = [], ?int $created = null): string
{
    return (string) json_encode([
        'id' => 'evt_'.Str::random(16),
        'object' => 'event',
        'type' => $type,
        'account' => $account ?? test()->account,
        'created' => $created ?? Carbon::now()->getTimestamp(),
        'livemode' => false,
        'data' => ['object' => $object + [
            'id' => $session ?? test()->session,
            'object' => 'checkout.session',
            'customer_details' => ['email' => 'guest@example.test', 'name' => 'Vendég Vera'],
        ]],
    ]);
}

function mc_deliver(string $payload): string
{
    $t = Carbon::now()->getTimestamp();

    test()->call('POST', '/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, MC_SIGNING),
    ], $payload)->assertOk();

    // By the provider's event id: the clock is frozen, so "the latest received"
    // would not tell two deliveries apart.
    $providerId = (string) json_decode($payload, true)['id'];
    $id = (string) DB::table('gateway_events')->where('provider', 'stripe-connect')->where('external_event_id', $providerId)->value('id');
    app(GatewayEventProcessor::class)->process($id);

    return $id;
}

function mc_state(string $eventId): string
{
    return (string) DB::table('gateway_event_processing')->where('gateway_event_id', $eventId)->value('state');
}

function mc_payment(string $id): object
{
    return mc_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->first());
}

function mc_outbox(string $name): array
{
    return mc_as_tenant(fn () => DB::table('outbox_events')->where('name', $name)->get()->all());
}

/**
 * @return list<Request>
 */
function mc_requests(): array
{
    return array_values(array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all()));
}

function mc_session_reads(): int
{
    return count(array_filter(mc_requests(), fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), '/v1/checkout/sessions/')));
}

it('a Checkout a merchant fiókján nyílik: Stripe-Account fejléc, a rekordból képzett kulcs, díj nélkül, a metadata csak címke', function () {
    $id = mc_start();

    $create = collect(mc_requests())->first(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/checkout/sessions'));
    expect($create)->not->toBeNull()
        ->and($create->header('Stripe-Account'))->toBe([$this->account])
        ->and($create->header('Idempotency-Key')[0] ?? '')->toStartWith('ventpay_')
        ->and($create['mode'])->toBe('payment')
        ->and($create['line_items'][0]['price_data']['currency'])->toBe('huf')
        ->and($create['line_items'][0]['price_data']['unit_amount'])->toBe(1200000)
        ->and($create['client_reference_id'])->toBe($id)
        ->and($create['metadata']['ventpay_merchant_payment'])->toBe($id)
        ->and($create['payment_intent_data'])->not->toHaveKey('application_fee_amount')
        ->and($create['payment_intent_data'])->not->toHaveKey('setup_future_usage')
        ->and($create->data())->not->toHaveKeys(['customer_creation', 'custom_text', 'customer']);

    expect(mc_payment($id)->checkout_reference)->toBe($this->session)
        ->and(DB::table('gateway_object_owners')->where('object_reference', $this->session)->first())
        ->tenant_id->toBe($this->tenant->id)
        ->object_kind->toBe('checkout_session')
        ->provider->toBe('stripe');
});

it('kártyamentésnél off_session beállítás, új vendég-ügyfél a merchant fiókján, és a mandátum szövege a fizetőgomb mellett', function () {
    mc_start(save: true);

    $create = collect(mc_requests())->first(fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/checkout/sessions'));
    expect($create['payment_intent_data']['setup_future_usage'])->toBe('off_session')
        ->and($create['customer_creation'])->toBe('always')
        ->and($create['custom_text']['submit']['message'])->toBe(MC_MANDATE)
        ->and($create->data())->not->toHaveKey('consent_collection');
});

it('a completed esemény után a visszakérdezett Checkout szerint succeeded; merchant_payment.succeeded megy ki; főkönyvi tétel nincs', function () {
    $id = mc_start();
    $journal = DB::table('journal_entries')->count();
    mc_read_back('checkout_session_paid');

    $event = mc_deliver(mc_event('checkout.session.completed'));

    $row = mc_payment($id);
    expect(mc_state($event))->toBe('processed')
        ->and($row->status)->toBe('succeeded')
        ->and($row->intent_reference)->toBe('pi_3MerchantAlpha0002')
        ->and($row->charge_reference)->toBe('ch_3MerchantAlpha0002')
        ->and($row->payment_method_id)->toBeNull()
        ->and($row->succeeded_at)->not->toBeNull()
        ->and(DB::table('journal_entries')->count())->toBe($journal);

    $read = collect(mc_requests())->last(fn (Request $r) => $r->method() === 'GET');
    expect($read->header('Stripe-Account'))->toBe([$this->account])
        ->and(urldecode($read->url()))->toContain('expand[0]=payment_intent');

    $events = mc_outbox('merchant_payment.succeeded');
    expect($events)->toHaveCount(1);
    $payload = json_decode((string) $events[0]->payload, true);
    expect($payload)->toMatchArray([
        'merchant_payment_id' => $id, 'merchant_id' => $this->merchant->id, 'status' => 'succeeded',
        'purpose' => 'deposit', 'amount_minor' => 12000, 'currency' => 'HUF', 'external_ref' => 'booking_1',
        'customer_ref' => 'vemoa:guest-1', 'merchant_ref' => 'vemoa:salon-1',
    ]);

    // A tárolt esemény a vendég adatait nem őrzi.
    $stored = (string) DB::table('gateway_events')->where('id', $event)->value('payload');
    expect($stored)->not->toContain('guest@example.test')->not->toContain('Vendég Vera');
});

it('a megismételt esemény semmit nem változtat: egy állapot, egy kimenő esemény', function () {
    mc_start();
    mc_read_back('checkout_session_paid');

    mc_deliver(mc_event('checkout.session.completed'));
    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_outbox('merchant_payment.succeeded'))->toHaveCount(1);
});

it('kártyamentésnél a visszakérdezett megerősítésből rögzül a vendég-ügyfél, a mandátum és a kártya — kártyaadat nélkül', function () {
    $id = mc_start(save: true);
    mc_read_back('checkout_session_paid_saved');

    mc_deliver(mc_event('checkout.session.completed'));

    [$customer, $mandate, $method, $row] = mc_as_tenant(fn () => [
        DB::table('merchant_customers')->first(),
        DB::table('merchant_mandates')->first(),
        DB::table('merchant_payment_methods')->first(),
        DB::table('merchant_payments')->where('id', $id)->first(),
    ]);

    expect($customer->provider_reference)->toBe('cus_GuestAlpha0001')
        ->and($customer->merchant_id)->toBe($this->merchant->id)
        ->and($mandate->text)->toBe(MC_MANDATE)
        ->and($mandate->text_version)->toBe('salon-2026-12')
        ->and(json_decode((string) $mandate->purposes, true))->toBe(['balance', 'pass'])
        ->and($mandate->max_amount_minor)->toBe(50000)
        ->and($mandate->currency)->toBe('HUF')
        ->and($mandate->accepted_country)->toBeNull()
        ->and($method->brand)->toBe('visa')
        ->and($method->last4)->toBe('4242')
        ->and($method->exp_month)->toBe(12)
        ->and($method->exp_year)->toBe(2030)
        ->and($method->scope)->toBe('merchant')
        ->and($method->mandate_id)->toBe($mandate->id)
        ->and($row->payment_method_id)->toBe($method->id);

    $audits = mc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_mandate.recorded')->get());
    expect($audits)->toHaveCount(1)
        ->and((string) $audits[0]->changes)->not->toContain('4242')->not->toContain('pm_');
});

it('ha a hosztolt oldal más mandátum-szöveget mutatott, a fizetés sikeres, de kártya és mandátum nem rögzül', function () {
    mc_start(save: true);
    mc_read_back('checkout_session_paid_saved', ['custom_text' => ['submit' => ['message' => 'Egy másik szöveg.']]]);

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_as_tenant(fn () => [DB::table('merchant_mandates')->count(), DB::table('merchant_payment_methods')->count()]))->toBe([0, 0])
        ->and(mc_outbox('merchant_payment.succeeded'))->toHaveCount(1);
});

it('mentést nem kért fizetésnél a visszakérdezett kártya sem rögzül', function () {
    mc_start();
    mc_read_back('checkout_session_paid_saved');

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_as_tenant(fn () => DB::table('merchant_mandates')->count()))->toBe(0);
});

it('a késleltetett fizetés bukása failed, ventPay-hibakóddal, és merchant_payment.failed megy ki', function () {
    $id = mc_start();
    mc_read_back('checkout_session_async_failed');

    mc_deliver(mc_event('checkout.session.async_payment_failed'));

    expect(mc_payment($id))->status->toBe('failed')->failure_code->toBe('card_declined');

    $payload = json_decode((string) mc_outbox('merchant_payment.failed')[0]->payload, true);
    expect($payload['failure_code'])->toBe('card_declined')
        ->and(json_encode($payload))->not->toContain('generic_decline');
});

it('a lejárt Checkout expired, kimenő esemény nélkül', function () {
    $id = mc_start();
    mc_read_back('checkout_session_expired');

    mc_deliver(mc_event('checkout.session.expired'));

    expect(mc_payment($id)->status)->toBe('expired')
        ->and(mc_outbox('merchant_payment.succeeded'))->toBe([])
        ->and(mc_outbox('merchant_payment.failed'))->toBe([]);
});

it('B1: idegen merchant eseménye a MI fizetésünk azonosítójával a metadatában semmit nem old fel', function () {
    $id = mc_start();
    mc_read_back('checkout_session_paid');

    $event = mc_deliver(mc_event(
        'checkout.session.completed',
        account: 'acct_1ForeignMerchant01',
        session: 'cs_test_a1ForeignSession001',
        object: ['client_reference_id' => $id, 'metadata' => ['ventpay_merchant_payment' => $id]],
        created: Carbon::now()->subHour()->getTimestamp(),
    ));

    expect(mc_state($event))->toBe('ignored')
        ->and(mc_payment($id)->status)->toBe('requires_payment_method')
        ->and(mc_session_reads())->toBe(0)
        ->and(mc_outbox('merchant_payment.succeeded'))->toBe([]);
});

it('B1: a mi Checkoutunk más fiókra hivatkozó eseménnyel — visszakérdezés és változás nélkül elbukik', function () {
    $id = mc_start();
    mc_read_back('checkout_session_paid');

    $event = mc_deliver(mc_event('checkout.session.completed', account: 'acct_1ForeignMerchant01'));

    expect(mc_state($event))->toBe('failed')
        ->and(mc_payment($id)->status)->toBe('requires_payment_method')
        ->and(mc_session_reads())->toBe(0);
});

it('B1: ha a visszakérdezett összeg vagy világ nem egyezik, semmi nem változik', function (array $overrides) {
    $id = mc_start();
    mc_read_back('checkout_session_paid', $overrides);

    $event = mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_state($event))->toBe('failed')
        ->and(mc_payment($id)->status)->toBe('requires_payment_method')
        ->and(mc_outbox('merchant_payment.succeeded'))->toBe([]);
})->with([
    'más összeg' => [['amount_total' => 100]],
    'más pénznem' => [['currency' => 'eur', 'amount_total' => 1200000]],
    'éles világ' => [['livemode' => true]],
]);

it('a még nyitott Checkout visszakérdezése nem mozdít semmit', function () {
    $id = mc_start();
    mc_read_back('checkout_session_created');

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_payment($id)->status)->toBe('requires_payment_method');
});

/*
 * The review round (2026-12-12): the confirmation the mandate is recorded from,
 * the order of the refusals, and the state machine's edges.
 */

it('BLOCKING: ha a visszakérdezés NEM adja vissza a mandátum szövegét, se mandátum, se kártya nem rögzül (a mentés a V4c /m/pay útja)', function () {
    $id = mc_start(save: true);
    mc_read_back('checkout_session_paid_saved', ['custom_text' => ['after_submit' => null, 'shipping_address' => null, 'submit' => null, 'terms_of_service_acceptance' => null]]);

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_as_tenant(fn () => [DB::table('merchant_mandates')->count(), DB::table('merchant_payment_methods')->count(), DB::table('merchant_customers')->count()]))
        ->toBe([0, 0, 0])
        ->and(mc_payment($id)->status)->toBe('succeeded')
        ->and(mc_payment($id)->payment_method_id)->toBeNull();
});

it('a vendég-ügyfél rögzítése auditált', function () {
    mc_start(save: true);
    mc_read_back('checkout_session_paid_saved');

    mc_deliver(mc_event('checkout.session.completed'));

    $audit = mc_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_customer.recorded')->first());
    expect($audit)->not->toBeNull()
        ->and((string) $audit->changes)->not->toContain('cus_');
});

it('ha a vendég ennél a merchantnál MÁS szolgáltatói ügyfélhez tartozik, nincs mandátum (árva sem) és kártya', function () {
    $id = mc_start(save: true);
    mc_as_tenant(fn () => DB::table('merchant_customers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id, 'livemode' => false,
        'merchant_id' => test()->merchant->id, 'customer_id' => test()->guest->id,
        'provider_reference' => 'cus_SomebodyElse0001', 'created_at' => now(), 'updated_at' => now(),
    ]));
    mc_read_back('checkout_session_paid_saved');

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_as_tenant(fn () => [DB::table('merchant_mandates')->count(), DB::table('merchant_payment_methods')->count()]))->toBe([0, 0])
        ->and(mc_payment($id)->status)->toBe('succeeded');
});

it('ha ugyanez a kártya egy MÁSIK vendégé ennél a merchantnál, nincs mandátum (árva sem), és a kártya nem mozdul', function () {
    mc_start(save: true);
    $other = mc_as_tenant(function () {
        $other = app(Customers::class)->create('vemoa:guest-2', null, 'vemoa:guest-2');
        $mandate = (string) Str::uuid();
        DB::table('merchant_mandates')->insert([
            'id' => $mandate, 'tenant_id' => test()->tenant->id, 'livemode' => false, 'merchant_id' => test()->merchant->id,
            'customer_id' => $other->id, 'text_version' => 'v0', 'text' => 'régi', 'purposes' => '["balance"]',
            'max_amount_minor' => 1000, 'currency' => 'HUF', 'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('merchant_payment_methods')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id, 'livemode' => false, 'merchant_id' => test()->merchant->id,
            'customer_id' => $other->id, 'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa',
            'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030, 'provider_reference' => 'pm_1GuestCardAlpha0001',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $other;
    });
    mc_read_back('checkout_session_paid_saved');

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_as_tenant(fn () => [DB::table('merchant_mandates')->count(), DB::table('merchant_payment_methods')->where('customer_id', $other->id)->count()]))->toBe([1, 1]);
});

it('állapotgép: completed + unpaid + processing intent → processing; utána az async_payment_succeeded → succeeded, egyetlen kimenő eseménnyel', function () {
    $id = mc_start();
    mc_read_back('checkout_session_paid', [
        'payment_status' => 'unpaid',
        'payment_intent' => ['id' => 'pi_3MerchantAlpha0002', 'object' => 'payment_intent', 'status' => 'processing', 'latest_charge' => null, 'setup_future_usage' => null, 'payment_method' => null],
    ]);

    mc_deliver(mc_event('checkout.session.completed'));
    expect(mc_payment($id)->status)->toBe('processing')
        ->and(mc_outbox('merchant_payment.succeeded'))->toBe([]);

    mc_read_back('checkout_session_paid');
    mc_deliver(mc_event('checkout.session.async_payment_succeeded'));
    mc_deliver(mc_event('checkout.session.async_payment_succeeded'));

    expect(mc_payment($id)->status)->toBe('succeeded')
        ->and(mc_outbox('merchant_payment.succeeded'))->toHaveCount(1);
});

it('állapotgép: egy késő, visszafelé mozdító visszakérdezés semmit nem ír', function () {
    $id = mc_start();
    mc_read_back('checkout_session_paid');
    mc_deliver(mc_event('checkout.session.completed'));
    $before = mc_payment($id);
    $audits = mc_as_tenant(fn () => DB::table('audit_logs')->count());

    mc_read_back('checkout_session_paid', [
        'payment_status' => 'unpaid',
        'payment_intent' => ['id' => 'pi_3MerchantAlpha0002', 'object' => 'payment_intent', 'status' => 'processing', 'latest_charge' => null, 'setup_future_usage' => null, 'payment_method' => null],
    ]);
    mc_deliver(mc_event('checkout.session.async_payment_succeeded'));

    expect(mc_payment($id))->toEqual($before)
        ->and(mc_as_tenant(fn () => DB::table('audit_logs')->count()))->toBe($audits);
});

it('NIT: a Checkout címe csak a szolgáltató saját hostja lehet; más host → a fizetés canceled', function () {
    $this->checkoutUrl = 'https://checkout.stripe.com.evil.example/c/pay/x';

    expect(fn () => mc_start())->toThrow(GatewayCallFailed::class);
    expect(mc_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))->toBe(['canceled']);
});

it('NIT: a fizetés a nyitáskori fiókhoz kötött — a merchant fiókcseréje után a régi fiók eseménye is rendeződik', function () {
    $id = mc_start();
    mc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', test()->merchant->id)->update(['account_reference' => 'acct_1CheckoutAlpha002']));
    mc_read_back('checkout_session_paid');

    mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_payment($id)->status)->toBe('succeeded')
        ->and(mc_payment($id)->account_reference)->toBe('acct_1CheckoutAlpha001');
});

/**
 * A paid-and-saved read-back for the current session, with its own card.
 */
function mc_read_back_saved(string $card): void
{
    $intent = mc_fixture('checkout_session_paid_saved')['payment_intent'];
    $intent['id'] = 'pi_3'.$card;
    $intent['latest_charge'] = 'ch_3'.$card;
    $intent['payment_method']['id'] = 'pm_1'.$card;

    mc_read_back('checkout_session_paid_saved', ['payment_intent' => $intent]);
}

function mc_api_headers(): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => test()->tenant->id, 'scope' => 'merchant_payments.read',
    ])), 'Accept' => 'application/json'];
}

it('a mentett kártya a /v1-ben: márka, utolsó négy, lejárat, a mandátum ideje — szolgáltatói azonosító nélkül; a lista lekérdezésszáma nem nő a kártyákkal', function () {
    mc_as_tenant(fn () => active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchant_payments.read'], 'customer_ref_prefix' => 'vemoa']));

    $ids = [];
    foreach (['CardOne0001', 'CardTwo0002'] as $i => $card) {
        $this->session = "cs_test_a1SavedCard000{$i}";
        $ids[] = mc_start(save: true);
        mc_read_back_saved($card);
        mc_deliver(mc_event('checkout.session.completed'));
    }

    $show = $this->withHeaders(mc_api_headers())->getJson("/v1/merchant-payments/{$ids[0]}")->assertOk()
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.payment_method.type', 'card')
        ->assertJsonPath('data.payment_method.brand', 'visa')
        ->assertJsonPath('data.payment_method.last4', '4242')
        ->assertJsonPath('data.payment_method.exp_month', 12)
        ->assertJsonPath('data.payment_method.exp_year', 2030)
        ->assertJsonPath('data.payment_method.scope', 'merchant')
        ->assertJsonPath('data.payment_method.mandate_recorded_at', '2026-12-12T12:00:00Z');
    expect(psp_leaks((string) $show->getContent()))->toBe([]);

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $list = $this->withHeaders(mc_api_headers())->getJson('/v1/merchant-payments')->assertOk();
        DB::disableQueryLog();
        expect(psp_leaks((string) $list->getContent()))->toBe([])
            ->and(array_filter(array_column($list->json('data'), 'payment_method')))->each->toHaveKeys(['brand', 'last4', 'exp_month', 'exp_year', 'mandate_recorded_at']);

        return count(DB::getQueryLog());
    };

    $withTwo = $count();

    $this->session = 'cs_test_a1SavedCard0002';
    mc_start(save: true);
    mc_read_back_saved('CardThree0003');
    mc_deliver(mc_event('checkout.session.completed'));

    expect($count())->toBe($withTwo);
});

it('a fizetés a saját tárolt szolgáltatóját és fiókját használja: a merchant fiókkapcsolatának cseréje után is rendeződik', function () {
    $id = mc_start();
    // The merchant's link now points elsewhere (the app role may not delete
    // it): the payment still settles on the provider and account it was
    // opened on, read from its own row.
    $moved = mc_as_tenant(fn () => DB::table('merchant_gateway_accounts')->where('merchant_id', test()->merchant->id)
        ->update(['provider' => 'null', 'account_reference' => 'null_acct_elsewhere']));
    expect($moved)->toBe(1);
    mc_read_back('checkout_session_paid');

    $event = mc_deliver(mc_event('checkout.session.completed'));

    expect(mc_state($event))->toBe('processed')
        ->and(mc_payment($id)->status)->toBe('succeeded');
});

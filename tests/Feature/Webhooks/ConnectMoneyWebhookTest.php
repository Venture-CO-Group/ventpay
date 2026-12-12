<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantChargeStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use App\Modules\Webhooks\Infrastructure\RoutingEventProcessor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V4b (ADR 0012 2., 11., 12., 14.): az off-session terhelés és a
 * visszatérítés a merchant fiókján (`Stripe-Account`), a rekordból képzett
 * kulccsal; a Connect-esemény csak trigger. Fizetés és visszatérítés csak a
 * ventPay SAJÁT tárolt terhelés-azonosítóján át oldható fel, a tárolt fiókkal
 * és világgal egyezve; a merchant saját, ventPay-en kívüli fizetése és
 * visszatérítése nem kerül a tükörbe. A Dashboardon indított visszatérítés egy
 * ismert terhelésen `origin: provider`. Főkönyvi tétel nincs.
 *
 * A fixture-ök a dokumentációból valók a #150-ig (tests/Fixtures/stripe/connect/README.md).
 */

const MX_SIGNING = 'ventpay-test-connect-signing-value';

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    config()->set('ventpay.payments.stripe.connect_webhook_secret', MX_SIGNING);

    $this->tenant = Tenant::create(['slug' => 'money-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->account = 'acct_1MoneyAlpha00001';
    $this->nextAccount = null;
    $this->intent = 'pi_3OffSessionAlpha0001';
    $this->charge = 'ch_3OffSessionAlpha0001';
    $this->chargeAnswer = [mx_fixture('payment_intent_succeeded'), 200];
    $this->intentRead = mx_fixture('payment_intent_succeeded');
    $this->refundAnswer = [mx_fixture('refund_pending'), 200];
    $this->refundRead = mx_fixture('refund_succeeded');
    $this->refundList = mx_fixture('refunds_list');

    Http::fake(function (Request $request) {
        $url = $request->url();
        $post = $request->method() === 'POST';

        return match (true) {
            $post && str_ends_with($url, '/v1/accounts') => Http::response(mx_fixture('account_created', ['id' => test()->nextAccount ?? test()->account, 'charges_enabled' => true])),
            $post && str_ends_with($url, '/cancel') && str_contains($url, '/v1/payment_intents/') => Http::response(mx_fixture('payment_intent_processing', ['status' => 'canceled'])),
            $post && str_ends_with($url, '/v1/payment_intents') => Http::response(test()->chargeAnswer[0], test()->chargeAnswer[1]),
            ! $post && str_contains($url, '/v1/payment_intents/') => Http::response(test()->intentRead),
            $post && str_ends_with($url, '/v1/checkout/sessions') => Http::response(mx_fixture('checkout_session_created', [
                'id' => 'cs_test_a1Recovery0001', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_a1Recovery0001',
            ])),
            $post && str_ends_with($url, '/v1/refunds') => Http::response(test()->refundAnswer[0], test()->refundAnswer[1]),
            ! $post && str_contains($url, '/v1/refunds/') => Http::response(test()->refundRead),
            ! $post && str_contains($url, '/v1/refunds') => Http::response(test()->refundList),
            default => null,
        };
    });

    $this->merchant = app(Merchants::class)->create(new MerchantDraft(
        externalRef: 'vemoa:salon-1', legalForm: LegalForm::Company, legalName: 'Próba Szalon Kft.',
        displayName: 'Próba Szalon', email: 'salon@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    ));
    DB::table('merchants')->where('id', $this->merchant->id)->update(['status' => 'active', 'charges_enabled' => true]);

    $this->guest = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1');
    $this->card = mx_saved_card();

    $this->context->forget();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mx_fixture(string $name, array $overrides = []): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return array_replace($decoded, $overrides);
}

/** Inside the bound tenant: the guest's card saved at the merchant with a mandate. */
function mx_saved_card(): string
{
    $now = Carbon::now();
    $tenant = test()->tenant->id;
    $merchant = test()->merchant->id;
    $guest = test()->guest->id;

    DB::table('merchant_customers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant,
        'customer_id' => $guest, 'provider_reference' => 'cus_GuestAlpha0001', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $mandate = (string) Str::uuid();
    DB::table('merchant_mandates')->insert([
        'id' => $mandate, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $guest,
        'text_version' => 'v1', 'text' => 'A szalon terhelheti.', 'purposes' => json_encode(['balance', 'pass']),
        'max_amount_minor' => 50000, 'currency' => 'HUF', 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        // Some tests here charge the card twice a day; the daily limit is
        // MerchantOffSessionApiTest's (#161).
        'max_charges_per_day' => 10,
    ]);
    $card = (string) Str::uuid();
    DB::table('merchant_payment_methods')->insert([
        'id' => $card, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $guest,
        'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242',
        'exp_month' => 12, 'exp_year' => 2030, 'provider_reference' => 'pm_1GuestCardAlpha0001', 'created_at' => $now, 'updated_at' => $now,
    ]);

    return $card;
}

function mx_as_tenant(callable $read): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

function mx_charge(int $amount = 30000): string
{
    return mx_as_tenant(fn () => app(MerchantCharges::class)->charge(new MerchantChargeStart(
        merchantId: test()->merchant->id,
        customerId: test()->guest->id,
        paymentMethodId: test()->card,
        purpose: MerchantPaymentPurpose::Balance,
        amount: Money::of($amount, app(Currencies::class)->get('HUF')),
        description: 'Hajvágás — maradék',
        successUrl: 'https://vemoa.test/booking/1/paid',
        cancelUrl: 'https://vemoa.test/booking/1',
        externalRef: 'booking_1',
    ))->payment->id);
}

function mx_payment(string $id): object
{
    return mx_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->first());
}

/** @return list<object> */
function mx_refunds(): array
{
    return mx_as_tenant(fn () => DB::table('merchant_refunds')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @return list<array<string, mixed>> */
function mx_outbox(string $name): array
{
    return mx_as_tenant(fn () => array_map(
        fn (object $row): array => json_decode((string) $row->payload, true),
        DB::table('outbox_events')->where('name', $name)->orderBy('id')->get()->all(),
    ));
}

/** @return list<Request> */
function mx_requests(string $method, string $path, bool $exact = false): array
{
    return array_values(array_filter(
        array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all()),
        fn (Request $r) => $r->method() === $method && ($exact ? parse_url($r->url(), PHP_URL_PATH) === $path : str_contains($r->url(), $path)),
    ));
}

/**
 * @param  array<string, mixed>  $object
 */
function mx_event(string $type, array $object, ?string $account = null, ?int $created = null): string
{
    return (string) json_encode([
        'id' => 'evt_'.Str::random(16),
        'object' => 'event',
        'type' => $type,
        'account' => $account ?? test()->account,
        'created' => $created ?? Carbon::now()->getTimestamp(),
        'livemode' => false,
        'data' => ['object' => $object],
    ]);
}

function mx_deliver(string $payload): string
{
    $t = Carbon::now()->getTimestamp();

    test()->call('POST', '/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, MX_SIGNING),
    ], $payload)->assertOk();

    $providerId = (string) json_decode($payload, true)['id'];
    $id = (string) DB::table('gateway_events')->where('provider', 'stripe-connect')->where('external_event_id', $providerId)->value('id');
    app(GatewayEventProcessor::class)->process($id);

    return $id;
}

function mx_state(string $eventId): string
{
    return (string) DB::table('gateway_event_processing')->where('gateway_event_id', $eventId)->value('state');
}

/**
 * @return array{payments: int, refunds: int, audits: int, outbox: int}
 */
function mx_counts(): array
{
    return mx_as_tenant(fn () => [
        'payments' => DB::table('merchant_payments')->count(),
        'refunds' => DB::table('merchant_refunds')->count(),
        'audits' => DB::table('audit_logs')->count(),
        'outbox' => DB::table('outbox_events')->count(),
    ]);
}

it('az off-session terhelés egyetlen hívás a merchant fiókján: Stripe-Account, rekordból képzett kulcs, off_session + confirm, díj nélkül', function () {
    $id = mx_charge();

    $calls = mx_requests('POST', '/v1/payment_intents');
    expect($calls)->toHaveCount(1);
    $call = $calls[0];

    expect($call->header('Stripe-Account'))->toBe([$this->account])
        ->and($call->header('Idempotency-Key')[0])->toBe('ventpay_'.hash('sha256', $this->tenant->id.':merchant-charge:merchant-payment:'.$id.':charge'))
        ->and($call['amount'])->toBe(3000000)
        ->and($call['currency'])->toBe('huf')
        ->and($call['customer'])->toBe('cus_GuestAlpha0001')
        ->and($call['payment_method'])->toBe('pm_1GuestCardAlpha0001')
        ->and($call['confirm'])->toBe('true')
        ->and($call['off_session'])->toBe('true')
        ->and($call['metadata']['ventpay_merchant_payment'])->toBe($id)
        ->and($call->data())->not->toHaveKey('application_fee_amount');

    $row = mx_payment($id);
    expect($row->status)->toBe('succeeded')
        ->and($row->intent_reference)->toBe($this->intent)
        ->and($row->charge_reference)->toBe($this->charge)
        ->and($row->account_reference)->toBe($this->account);
});

it('authentication_required: requires_action, és a vendég új hosztolt oldalt kap a merchant fiókján — mentés és ügyfél nélkül', function () {
    $this->chargeAnswer = [mx_fixture('payment_intent_error_authentication_required'), 402];

    $id = mx_charge();

    expect(mx_payment($id)->status)->toBe('requires_action')
        ->and(mx_payment($id)->checkout_reference)->toBe('cs_test_a1Recovery0001')
        ->and(mx_requests('POST', '/v1/payment_intents', exact: true))->toHaveCount(1);

    $checkout = mx_requests('POST', '/v1/checkout/sessions')[0];
    expect($checkout->header('Stripe-Account'))->toBe([$this->account])
        ->and($checkout['line_items'][0]['price_data']['unit_amount'])->toBe(3000000)
        ->and($checkout['success_url'])->toBe('https://vemoa.test/booking/1/paid')
        ->and($checkout['payment_intent_data'])->not->toHaveKey('setup_future_usage')
        ->and($checkout->data())->not->toHaveKeys(['customer', 'customer_creation', 'custom_text']);

    expect(mx_outbox('merchant_payment.requires_action'))->toHaveCount(1);

    // S4: the declined intent is closed first, on the same account, with its own key.
    $cancel = mx_requests('POST', '/v1/payment_intents/'.$this->intent.'/cancel');
    $order = array_map(fn (Request $r) => $r->url(), array_merge(mx_requests('POST', '/cancel'), mx_requests('POST', '/v1/checkout/sessions')));
    expect($cancel)->toHaveCount(1)
        ->and($cancel[0]->header('Stripe-Account'))->toBe([$this->account])
        ->and($cancel[0]->header('Idempotency-Key')[0])->toBe('ventpay_'.hash('sha256', $this->tenant->id.':merchant-intent-cancel:merchant-payment:'.$id.':cancel-intent'))
        ->and(array_search($cancel[0]->url(), array_map(fn (array $p) => $p[0]->url(), Http::recorded()->all()), true))
        ->toBeLessThan(array_search(mx_requests('POST', '/v1/checkout/sessions')[0]->url(), array_map(fn (array $p) => $p[0]->url(), Http::recorded()->all()), true));
});

it('elutasított kártya: failed, ventPay-hibakóddal', function () {
    $this->chargeAnswer = [mx_fixture('payment_intent_error_declined'), 402];

    $id = mx_charge();

    expect(mx_payment($id))->status->toBe('failed')->failure_code->toBe('insufficient_funds');
});

it('olvashatatlan válasz (502 HTML): processing — a terhelés megtörténhetett; a söprögető ugyanazzal a kulccsal kérdez újra', function () {
    $this->chargeAnswer = ['<html>bad gateway</html>', 502];

    $id = mx_charge();
    expect(mx_payment($id))->status->toBe('processing')->intent_reference->toBeNull();

    $this->chargeAnswer = [mx_fixture('payment_intent_succeeded'), 200];
    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    $counts = mx_as_tenant(fn () => app(MerchantCharges::class)->sweep());

    $keys = array_map(fn (Request $r) => $r->header('Idempotency-Key')[0], mx_requests('POST', '/v1/payment_intents'));
    expect($counts['replayed'])->toBe(1)
        ->and(array_unique($keys))->toHaveCount(1)
        ->and($keys)->toHaveCount(2)
        ->and(mx_payment($id)->status)->toBe('succeeded');
});

it('a söprögető a kulcs emlékezetén túl nem kérdez újra, hanem riaszt', function () {
    $this->chargeAnswer = ['<html>bad gateway</html>', 502];
    $id = mx_charge();

    Carbon::setTestNow(Carbon::now()->addHours(24));
    $counts = mx_as_tenant(fn () => app(MerchantCharges::class)->sweep());

    // Handed to a person once (S6), not a failure every run.
    expect($counts)->toMatchArray(['replayed' => 0, 'attention' => 1, 'failed' => 0])
        ->and(mx_requests('POST', '/v1/payment_intents'))->toHaveCount(1)
        ->and(mx_payment($id)->status)->toBe('processing');
});

it('a payment_intent.succeeded esemény a merchant fiókjáról visszakérdezve rendezi a feldolgozás alatti off-session fizetést; főkönyvi tétel nincs', function () {
    $this->chargeAnswer = [mx_fixture('payment_intent_processing'), 200];
    $id = mx_charge();
    expect(mx_payment($id)->status)->toBe('processing');
    $journal = DB::table('journal_entries')->count();

    $event = mx_deliver(mx_event('payment_intent.succeeded', ['id' => $this->intent, 'object' => 'payment_intent', 'status' => 'succeeded', 'metadata' => []]));

    $read = mx_requests('GET', '/v1/payment_intents/'.$this->intent);
    expect(mx_state($event))->toBe('processed')
        ->and(mx_payment($id)->status)->toBe('succeeded')
        ->and($read)->toHaveCount(1)
        ->and($read[0]->header('Stripe-Account'))->toBe([$this->account])
        ->and(mx_outbox('merchant_payment.succeeded'))->toHaveCount(1)
        ->and(DB::table('journal_entries')->count())->toBe($journal);
});

it('a hosztolt Checkout saját fizetési szándékának eseménye nem az off-session úté: figyelmen kívül, hiba nélkül', function () {
    $before = mx_counts();

    $event = mx_deliver(mx_event('payment_intent.succeeded', ['id' => 'pi_3SomeCheckoutIntent', 'object' => 'payment_intent']));

    expect(mx_state($event))->toBe('ignored')
        ->and(mx_counts())->toBe($before)
        ->and(mx_requests('GET', '/v1/payment_intents/'))->toBe([]);
});

it('B1: a visszakérdezett összeg vagy világ eltér — semmi nem változik, az esemény elbukik', function (array $overrides) {
    $this->chargeAnswer = [mx_fixture('payment_intent_processing'), 200];
    $id = mx_charge();
    $this->intentRead = mx_fixture('payment_intent_succeeded', $overrides);

    $event = mx_deliver(mx_event('payment_intent.succeeded', ['id' => $this->intent, 'object' => 'payment_intent']));

    expect(mx_state($event))->toBe('failed')
        ->and(mx_payment($id)->status)->toBe('processing');
})->with([
    'más összeg' => [['amount' => 3100000]],
    'más világ' => [['livemode' => true]],
]);

it('API-visszatérítés a merchant fiókján: a fizetési szándékra, a sor kulcsával, ok-leképzéssel, díj-visszatérítés nélkül (a díj 0)', function () {
    $id = mx_charge();

    $refund = mx_as_tenant(fn () => app(MerchantRefunds::class)->refund($id, Money::of(10000, app(Currencies::class)->get('HUF')), MerchantRefundReason::AppointmentCanceledByMerchant));

    $call = mx_requests('POST', '/v1/refunds')[0];
    expect($call->header('Stripe-Account'))->toBe([$this->account])
        ->and($call->header('Idempotency-Key')[0])->toBe('ventpay_'.hash('sha256', $this->tenant->id.':merchant-refund:merchant-refund:'.$refund->id))
        ->and($call['payment_intent'])->toBe($this->intent)
        ->and($call['amount'])->toBe(1000000)
        // Not the guest's request: no reason of the provider's says it (review NIT).
        ->and($call->data())->not->toHaveKeys(['reason', 'refund_application_fee'])
        ->and($refund->status->value)->toBe('pending');

    $row = mx_refunds()[0];
    expect($row)->provider_reference->toBe('re_3OffSessionAlpha0001')->origin->toBe('api')->reason->toBe('appointment_canceled_by_merchant')
        ->and(mx_payment($id)->status)->toBe('partially_refunded');
});

it('refund.updated a mi visszatérítésünkre: pending → succeeded, egy merchant_payment.refunded eseménnyel (origin: api)', function () {
    $id = mx_charge();
    mx_as_tenant(fn () => app(MerchantRefunds::class)->refund($id, Money::of(10000, app(Currencies::class)->get('HUF')), null));

    $event = mx_deliver(mx_event('refund.updated', ['id' => 're_3OffSessionAlpha0001', 'object' => 'refund']));
    mx_deliver(mx_event('charge.refund.updated', ['id' => 're_3OffSessionAlpha0001', 'object' => 'refund']));

    expect(mx_state($event))->toBe('processed')
        ->and(mx_refunds())->toHaveCount(1)
        ->and(mx_refunds()[0]->status)->toBe('succeeded');

    $events = mx_outbox('merchant_payment.refunded');
    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray([
            'merchant_payment_id' => $id, 'status' => 'partially_refunded', 'refund_amount_minor' => 10000,
            'amount_refunded_minor' => 10000, 'origin' => 'api', 'customer_ref' => 'vemoa:guest-1', 'merchant_ref' => 'vemoa:salon-1',
        ]);
});

it('a Dashboardon indított visszatérítés egy ismert terhelésen origin: provider-rel jelenik meg (charge.refunded)', function () {
    $id = mx_charge();
    $this->refundList = mx_fixture('refunds_list', ['data' => [
        mx_fixture('refund_succeeded', ['id' => 're_3DashboardRefund01', 'amount' => 3000000]),
    ]]);

    $event = mx_deliver(mx_event('charge.refunded', ['id' => $this->charge, 'object' => 'charge']));

    $list = mx_requests('GET', '/v1/refunds');
    expect(mx_state($event))->toBe('processed')
        ->and($list[0]->header('Stripe-Account'))->toBe([$this->account])
        ->and(urldecode($list[0]->url()))->toContain('charge='.$this->charge)
        ->and(mx_refunds())->toHaveCount(1)
        ->and(mx_refunds()[0])->origin->toBe('provider')->amount_minor->toBe(30000)
        ->and(mx_payment($id)->status)->toBe('refunded')
        ->and(mx_outbox('merchant_payment.refunded')[0])->toMatchArray(['origin' => 'provider', 'status' => 'refunded']);
});

it('refund.created a mi hivatkozás nélkül maradt visszatérítésünkre: átveszi, nem kettőz', function () {
    $id = mx_charge();
    $this->refundAnswer = ['<html>timeout</html>', 504];
    $refund = mx_as_tenant(fn () => app(MerchantRefunds::class)->refund($id, Money::of(10000, app(Currencies::class)->get('HUF')), null));
    expect(mx_refunds()[0]->provider_reference)->toBeNull()
        ->and($refund->status->value)->toBe('pending');

    mx_deliver(mx_event('refund.created', ['id' => 're_3OffSessionAlpha0001', 'object' => 'refund']));

    expect(mx_refunds())->toHaveCount(1)
        ->and(mx_refunds()[0])->provider_reference->toBe('re_3OffSessionAlpha0001')->origin->toBe('api')->status->toBe('succeeded');
});

it('B1: a merchant saját, ventPay-en kívüli terhelésének visszatérítése nem kerül a tükörbe', function () {
    mx_charge();
    $this->refundRead = mx_fixture('refund_succeeded', ['id' => 're_3NotOurs000001', 'charge' => 'ch_3MerchantOwnSale01']);
    $this->refundList = mx_fixture('refunds_list', ['data' => [mx_fixture('refund_succeeded', ['charge' => 'ch_3MerchantOwnSale01'])]]);
    $before = mx_counts();

    $byRefund = mx_deliver(mx_event('refund.updated', ['id' => 're_3NotOurs000001', 'object' => 'refund', 'metadata' => ['ventpay_merchant_payment' => 'x']]));
    $byCharge = mx_deliver(mx_event('charge.refunded', ['id' => 'ch_3MerchantOwnSale01', 'object' => 'charge']));

    expect(mx_state($byRefund))->toBe('ignored')
        ->and(mx_state($byCharge))->toBe('ignored')
        ->and(mx_counts())->toBe($before);
});

it('B1: idegen fiók eseménye a MI terhelésünk azonosítójával semmit nem old fel', function () {
    mx_charge();
    $before = mx_counts();

    $event = mx_deliver(mx_event('charge.refunded', ['id' => $this->charge, 'object' => 'charge'], account: 'acct_1SomebodyElse0001', created: Carbon::now()->subHour()->getTimestamp()));

    expect(mx_state($event))->toBe('ignored')
        ->and(mx_counts())->toBe($before)
        ->and(mx_requests('GET', '/v1/refunds'))->toBe([]);
});

it('a visszajött (failed) visszatérítés visszanyitja a fizetést', function () {
    $id = mx_charge();
    $this->refundAnswer = [mx_fixture('refund_succeeded', ['amount' => 3000000]), 200];
    mx_as_tenant(fn () => app(MerchantRefunds::class)->refund($id, null, null));
    expect(mx_payment($id)->status)->toBe('refunded');

    $this->refundRead = mx_fixture('refund_succeeded', ['status' => 'failed', 'amount' => 3000000]);
    mx_deliver(mx_event('refund.failed', ['id' => 're_3OffSessionAlpha0001', 'object' => 'refund']));

    expect(mx_refunds()[0]->status)->toBe('failed')
        ->and(mx_payment($id))->status->toBe('succeeded')->amount_refunded_minor->toBe(0);
});

it('S1: a kulcs-ütközés (409 idempotency_error) nem elutasítás — a terhelés processing, a visszatérítés pending', function () {
    $conflict = ['error' => ['type' => 'idempotency_error', 'message' => 'Keys for idempotent requests can only be used with the same parameters.']];
    $this->chargeAnswer = [$conflict, 409];
    $id = mx_charge();
    expect(mx_payment($id)->status)->toBe('processing');

    $this->chargeAnswer = [mx_fixture('payment_intent_succeeded'), 200];
    $paid = mx_charge();
    $this->refundAnswer = [['error' => ['type' => 'invalid_request_error', 'code' => 'idempotency_key_in_use', 'message' => 'in use']], 409];
    $refund = mx_as_tenant(fn () => app(MerchantRefunds::class)->refund($paid, Money::of(1000, app(Currencies::class)->get('HUF')), null));

    expect($refund->status->value)->toBe('pending');
});

it('S2: a megérkezett, de nem olvasható válasz (ismeretlen pénznem) után a terhelés processing, nem canceled', function () {
    $this->chargeAnswer = [mx_fixture('payment_intent_succeeded', ['currency' => 'xyz']), 200];

    $id = mx_charge();

    expect(mx_payment($id)->status)->toBe('processing');
});

it('NIT: a kliens indulás előtti ellenőrzése (nincs rögzített szolgáltatói fiók) ki sem ment kérés — canceled, a kulcs szabad', function () {
    $gone = mx_as_tenant(fn () => DB::table('gateway_accounts')->where('provider', 'stripe')->delete());
    expect($gone)->toBe(1);

    expect(fn () => mx_charge())->toThrow(GatewayRequestNotSent::class);

    expect(mx_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))->toBe(['canceled'])
        ->and(mx_as_tenant(fn () => DB::table('merchant_payments')->whereNotNull('request_key')->count()))->toBe(0)
        ->and(mx_requests('POST', '/v1/payment_intents', exact: true))->toBe([]);
});

it('S13: nem nulla díjnál a díj a terhelésen megy, és visszatérítéskor arányosan vissza (az adapter)', function () {
    $gateway = mx_as_tenant(fn () => app(GatewayFactory::class)->make('stripe'));
    $huf = app(Currencies::class)->get('HUF');

    mx_as_tenant(fn () => $gateway->chargeMerchantOffSession(new MerchantChargeRequest(
        $this->account, (string) Str::uuid(), Money::of(30000, $huf), Money::of(300, $huf), 'cus_GuestAlpha0001', 'pm_1GuestCardAlpha0001', 'fee-charge',
    )));
    mx_as_tenant(fn () => $gateway->refundMerchantPayment(new MerchantRefundRequest(
        $this->account, $this->intent, (string) Str::uuid(), Money::of(10000, $huf), true, MerchantRefundReason::Duplicate, 'fee-refund',
    )));

    expect(mx_requests('POST', '/v1/payment_intents')[0]['application_fee_amount'])->toBe(30000)
        ->and(mx_requests('POST', '/v1/refunds')[0]['refund_application_fee'])->toBe('true')
        ->and(mx_requests('POST', '/v1/refunds')[0]['reason'])->toBe('duplicate');
});

it('S8: egy MÁSIK, ismert merchant fiókjáról jövő esemény a mi X-beli azonosítóinkkal semmit nem old fel', function () {
    $this->nextAccount = 'acct_1MoneyBeta000001';
    mx_as_tenant(fn () => app(Merchants::class)->create(new MerchantDraft(
        externalRef: 'vemoa:salon-2', legalForm: LegalForm::Company, legalName: 'Másik Szalon Kft.',
        displayName: 'Másik Szalon', email: 'salon2@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    )));
    $this->chargeAnswer = [mx_fixture('payment_intent_processing'), 200];
    $id = mx_charge();
    $before = mx_counts();

    $byIntent = mx_deliver(mx_event('payment_intent.succeeded', ['id' => $this->intent, 'object' => 'payment_intent'], account: 'acct_1MoneyBeta000001'));
    $byRefund = mx_deliver(mx_event('refund.updated', ['id' => 're_3OffSessionAlpha0001', 'object' => 'refund'], account: 'acct_1MoneyBeta000001'));
    $byCharge = mx_deliver(mx_event('charge.refunded', ['id' => $this->charge, 'object' => 'charge'], account: 'acct_1MoneyBeta000001'));

    expect(mx_state($byIntent))->toBeIn(['ignored', 'failed'])
        ->and(mx_state($byRefund))->toBe('ignored')
        ->and(mx_state($byCharge))->toBe('ignored')
        ->and(mx_payment($id)->status)->toBe('processing')
        ->and(mx_counts())->toBe($before)
        ->and(mx_requests('GET', '/v1/payment_intents/'))->toBe([]);
});

it('S9: a Connect pénz-esemény tárolt törzséből a nyugta-cím, a leírás és a metadata kimarad', function () {
    $event = mx_deliver(mx_event('charge.refunded', [
        'id' => 'ch_3MerchantOwnSale01', 'object' => 'charge', 'receipt_url' => 'https://pay.stripe.com/receipts/x',
        'description' => 'Hajvágás — Kiss Anna', 'metadata' => ['guest' => 'Kiss Anna'],
        'refunds' => ['data' => [['id' => 're_1', 'description' => 'Kiss Anna', 'metadata' => ['note' => 'x']]]],
    ]));

    $stored = (string) DB::table('gateway_events')->where('id', $event)->value('payload');
    expect($stored)->not->toContain('receipts')->not->toContain('Kiss Anna')->not->toContain('"metadata"')->not->toContain('"description"');
});

it('NIT: a még rögzítés alatt álló off-session hívás szándékának eseménye nem vész el: friss esemény újrapróbálásra vár, régi figyelmen kívül', function () {
    $this->chargeAnswer = ['<html>bad gateway</html>', 502];
    mx_charge();

    expect(fn () => mx_deliver(mx_event('payment_intent.succeeded', ['id' => 'pi_3NotYetAttached01', 'object' => 'payment_intent'])))
        ->toThrow(UnresolvedGatewayObject::class);

    $old = mx_deliver(mx_event('payment_intent.succeeded', ['id' => 'pi_3NotYetAttached02', 'object' => 'payment_intent'], created: Carbon::now()->subHour()->getTimestamp()));
    expect(mx_state($old))->toBe('ignored');
});

it('a feliratkozott Connect-események listája a V4b eseményeivel bővül', function () {
    expect(RoutingEventProcessor::connectEvents())->toContain(
        'payment_intent.succeeded', 'payment_intent.payment_failed', 'payment_intent.requires_action', 'payment_intent.processing',
        'charge.refunded', 'charge.refund.updated', 'refund.created', 'refund.updated', 'refund.failed',
    );
});

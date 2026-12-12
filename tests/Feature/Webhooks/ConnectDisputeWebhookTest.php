<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;
use App\Modules\Payments\Domain\Merchant\MerchantDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantChargeStart;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Connect V4c (ADR 0012 2., 6., 11., 13.; spec 12.6): a vita a merchant fiókján
 * él, a ventPay csak tükrözi. A `charge.dispute.*` esemény csak trigger: a vita
 * a merchant fiókjáról visszakérdezve, és CSAK a ventPay saját tárolt
 * terhelés-azonosítóján át kötődik egy merchant-fizetéshez, a tárolt fiókkal és
 * világgal egyezve (B1). A merchant saját, ventPay-en kívüli forgalmának vitája
 * nem kerül a tükörbe. Főkönyvi tétel nincs; kimenő esemény
 * `merchant_payment.disputed` és `merchant_dispute.closed`.
 *
 * A fixture-ök a dokumentációból valók a #150-ig (tests/Fixtures/stripe/connect/README.md).
 */

const DX_SIGNING = 'ventpay-test-connect-signing-value';

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');
    config()->set('ventpay.payments.stripe.connect_webhook_secret', DX_SIGNING);

    $this->tenant = Tenant::create(['slug' => 'dispute-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->account = 'acct_1DisputeAlpha0001';
    $this->nextAccount = null;
    $this->disputeRead = dx_fixture('dispute_needs_response');

    Http::fake(function (Request $request) {
        $url = $request->url();
        $post = $request->method() === 'POST';

        return match (true) {
            $post && str_ends_with($url, '/v1/accounts') => Http::response(dx_fixture('account_created', ['id' => test()->nextAccount ?? test()->account, 'charges_enabled' => true])),
            $post && str_ends_with($url, '/v1/payment_intents') => Http::response(dx_fixture('payment_intent_succeeded')),
            ! $post && str_contains($url, '/v1/disputes/') => Http::response(test()->disputeRead),
            default => null,
        };
    });

    $this->merchant = dx_merchant('vemoa:salon-1');
    $this->guest = app(Customers::class)->create('vemoa:guest-1', null, 'vemoa:guest-1');
    $this->card = dx_saved_card($this->merchant->id);

    $this->context->forget();

    $this->payment = dx_charge();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function dx_fixture(string $name, array $overrides = []): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);

    return array_replace($decoded, $overrides);
}

function dx_merchant(string $ref): object
{
    $merchant = app(Merchants::class)->create(new MerchantDraft(
        externalRef: $ref, legalForm: LegalForm::Company, legalName: 'Próba Szalon Kft.',
        displayName: 'Próba Szalon', email: 'salon@example.com', phone: null, url: null,
        businessCategory: BusinessCategory::HairSalon, country: 'HU', currency: 'HUF',
        taxNumber: null, euVatNumber: null, registeredAddress: null, representative: null,
    ));
    DB::table('merchants')->where('id', $merchant->id)->update(['status' => 'active', 'charges_enabled' => true]);

    return $merchant;
}

/** Inside the bound tenant: the guest's card saved at the merchant with a mandate. */
function dx_saved_card(string $merchant): string
{
    $now = Carbon::now();
    $tenant = test()->tenant->id;
    $guest = test()->guest->id;

    DB::table('merchant_customers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant,
        'customer_id' => $guest, 'provider_reference' => 'cus_GuestAlpha0001', 'created_at' => $now, 'updated_at' => $now,
    ]);
    $mandate = (string) Str::uuid();
    DB::table('merchant_mandates')->insert([
        'id' => $mandate, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $guest,
        'text_version' => 'v1', 'text' => 'A szalon terhelheti.', 'purposes' => json_encode(['balance']),
        'max_amount_minor' => 50000, 'currency' => 'HUF', 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
    ]);
    $card = (string) Str::uuid();
    DB::table('merchant_payment_methods')->insert([
        'id' => $card, 'tenant_id' => $tenant, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $guest,
        'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242',
        'exp_month' => 12, 'exp_year' => 2030, 'provider_reference' => 'pm_1GuestCardAlpha0001', 'created_at' => $now, 'updated_at' => $now,
    ]);

    return $card;
}

function dx_as_tenant(callable $read): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

/** A succeeded off-session payment whose charge is ch_3OffSessionAlpha0001. */
function dx_charge(): string
{
    return dx_as_tenant(fn () => app(MerchantCharges::class)->charge(new MerchantChargeStart(
        merchantId: test()->merchant->id,
        customerId: test()->guest->id,
        paymentMethodId: test()->card,
        purpose: MerchantPaymentPurpose::Balance,
        amount: Money::of(30000, app(Currencies::class)->get('HUF')),
        description: 'Hajvágás — maradék',
        successUrl: 'https://vemoa.test/booking/1/paid',
        cancelUrl: 'https://vemoa.test/booking/1',
        externalRef: 'booking_1',
    ))->payment->id);
}

/** @return list<object> */
function dx_disputes(): array
{
    return dx_as_tenant(fn () => DB::table('merchant_disputes')->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @return list<array<string, mixed>> */
function dx_outbox(string $name): array
{
    return dx_as_tenant(fn () => array_map(
        fn (object $row): array => json_decode((string) $row->payload, true),
        DB::table('outbox_events')->where('name', $name)->orderBy('sequence')->get()->all(),
    ));
}

/** @return list<Request> */
function dx_requests(string $path): array
{
    return array_values(array_filter(
        array_map(fn (array $pair): Request => $pair[0], Http::recorded()->all()),
        fn (Request $r) => $r->method() === 'GET' && str_contains($r->url(), $path),
    ));
}

/**
 * @param  array<string, mixed>  $object
 */
function dx_event(string $type, array $object, ?string $account = null): string
{
    return (string) json_encode([
        'id' => 'evt_'.Str::random(16),
        'object' => 'event',
        'type' => $type,
        'account' => $account ?? test()->account,
        'created' => Carbon::now()->getTimestamp(),
        'livemode' => false,
        'data' => ['object' => $object],
    ]);
}

function dx_deliver(string $payload): string
{
    $t = Carbon::now()->getTimestamp();

    test()->call('POST', '/webhooks/stripe-connect', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => 't='.$t.',v1='.hash_hmac('sha256', $t.'.'.$payload, DX_SIGNING),
    ], $payload)->assertOk();

    $providerId = (string) json_decode($payload, true)['id'];
    $id = (string) DB::table('gateway_events')->where('provider', 'stripe-connect')->where('external_event_id', $providerId)->value('id');
    app(GatewayEventProcessor::class)->process($id);

    return $id;
}

function dx_state(string $eventId): string
{
    return (string) DB::table('gateway_event_processing')->where('gateway_event_id', $eventId)->value('state');
}

/**
 * @return array{disputes: int, audits: int, outbox: int}
 */
function dx_counts(): array
{
    return dx_as_tenant(fn () => [
        'disputes' => DB::table('merchant_disputes')->count(),
        'audits' => DB::table('audit_logs')->count(),
        'outbox' => DB::table('outbox_events')->count(),
    ]);
}

it('charge.dispute.created a mi terhelésünkön: a merchant fiókjáról visszakérdezve tükröződik, egy merchant_payment.disputed eseménnyel; főkönyvi tétel nincs', function () {
    $journal = DB::table('journal_entries')->count();

    $event = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute', 'charge' => 'ch_3OffSessionAlpha0001']));

    expect(dx_state($event))->toBe('processed');

    $reads = dx_requests('/v1/disputes/du_1DisputeAlpha0001');
    expect($reads)->toHaveCount(1)
        ->and($reads[0]->header('Stripe-Account')[0] ?? null)->toBe($this->account);

    $disputes = dx_disputes();
    expect($disputes)->toHaveCount(1)
        ->and($disputes[0]->merchant_payment_id)->toBe($this->payment)
        ->and($disputes[0]->status)->toBe('needs_response')
        ->and($disputes[0]->reason_code)->toBe('not_received')
        ->and((int) $disputes[0]->amount_minor)->toBe(30000)
        ->and((bool) $disputes[0]->funds_withdrawn)->toBeTrue()
        ->and(Carbon::parse($disputes[0]->evidence_due_by)->getTimestamp())->toBe(1798243200)
        ->and((bool) dx_as_tenant(fn () => DB::table('merchant_payments')->where('id', $this->payment)->value('disputed')))->toBeTrue();

    $out = dx_outbox('merchant_payment.disputed');
    expect($out)->toHaveCount(1)
        ->and($out[0])->toMatchArray([
            'merchant_payment_id' => $this->payment,
            'merchant_dispute_id' => $disputes[0]->id,
            'merchant_id' => $this->merchant->id,
            'dispute_status' => 'needs_response',
            'reason_code' => 'not_received',
            'dispute_amount_minor' => 30000,
            'currency' => 'HUF',
            'customer_ref' => 'vemoa:guest-1',
            'merchant_ref' => 'vemoa:salon-1',
        ])
        ->and($out[0]['evidence_due_by'])->toBe('2026-12-26T00:00:00+00:00')
        ->and(dx_outbox('merchant_dispute.closed'))->toBe([])
        ->and(DB::table('journal_entries')->count())->toBe($journal);
});

it('a megismételt és a későbbi frissítő esemény nem küld második merchant_payment.disputed eseményt', function () {
    dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'under_review']);
    dx_deliver(dx_event('charge.dispute.updated', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_disputes())->toHaveCount(1)
        ->and(dx_disputes()[0]->status)->toBe('under_review')
        ->and(dx_outbox('merchant_payment.disputed'))->toHaveCount(1);
});

it('charge.dispute.closed: lost — merchant_dispute.closed egyszer, outcome és funds_withdrawn a visszakérdezésből', function () {
    dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'lost']);

    $closed = dx_event('charge.dispute.closed', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']);
    dx_deliver($closed);
    dx_deliver(dx_event('charge.dispute.closed', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    $dispute = dx_disputes()[0];
    expect($dispute->status)->toBe('lost')
        ->and($dispute->closed_at)->not->toBeNull();

    $out = dx_outbox('merchant_dispute.closed');
    expect($out)->toHaveCount(1)
        ->and($out[0])->toMatchArray([
            'merchant_dispute_id' => $dispute->id,
            'merchant_payment_id' => $this->payment,
            'merchant_id' => $this->merchant->id,
            'outcome' => 'lost',
            'funds_withdrawn' => true,
            'dispute_amount_minor' => 30000,
            'currency' => 'HUF',
            'customer_ref' => 'vemoa:guest-1',
            'merchant_ref' => 'vemoa:salon-1',
        ]);
});

it('egy chargeback nélkül lezárt megkeresés (warning_closed) won-ként, funds_withdrawn=false-szal zárul', function () {
    $this->disputeRead = dx_fixture('dispute_inquiry_closed');

    dx_deliver(dx_event('charge.dispute.closed', ['id' => 'du_1DisputeAlpha0002', 'object' => 'dispute']));

    $dispute = dx_disputes()[0];
    expect($dispute->status)->toBe('won')
        ->and($dispute->reason_code)->toBe('fraudulent')
        ->and((bool) $dispute->funds_withdrawn)->toBeFalse()
        ->and($dispute->evidence_due_by)->toBeNull()
        ->and(dx_outbox('merchant_payment.disputed'))->toHaveCount(1)
        ->and(dx_outbox('merchant_dispute.closed')[0])->toMatchArray(['outcome' => 'won', 'funds_withdrawn' => false]);
});

it('a figyelmeztetés-állapotok a ventPay zárt listájára képződnek: warning_needs_response → needs_response, warning_under_review → under_review', function (string $stripe, string $ours) {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => $stripe]);

    dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_disputes()[0]->status)->toBe($ours);
})->with([
    ['warning_needs_response', 'needs_response'],
    ['warning_under_review', 'under_review'],
]);

it('a szolgáltató vita-okai a ventPay zárt listájára képződnek, ismeretlen → other', function (string $stripe, string $ours) {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['reason' => $stripe]);

    dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_disputes()[0]->reason_code)->toBe($ours);
})->with([
    ['fraudulent', 'fraudulent'],
    ['product_not_received', 'not_received'],
    ['product_unacceptable', 'not_as_described'],
    ['duplicate', 'duplicate'],
    ['subscription_canceled', 'canceled'],
    ['credit_not_processed', 'credit_not_processed'],
    ['unrecognized', 'unrecognized'],
    ['general', 'other'],
    ['some_future_reason', 'other'],
]);

it('B1: a merchant saját, ventPay-en kívüli terhelésének vitája nem kerül a tükörbe', function () {
    $before = dx_counts();
    $this->disputeRead = dx_fixture('dispute_needs_response', ['charge' => 'ch_3MerchantOwnSale0001', 'payment_intent' => 'pi_3MerchantOwnSale0001']);

    $event = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_state($event))->toBe('ignored')
        ->and(dx_counts())->toBe($before);
});

it('B1: egy MÁSIK ismert merchant fiókjáról jövő, a mi terhelésünket nevező vita nem old fel semmit', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->nextAccount = 'acct_1DisputeOther0002';
    dx_merchant('vemoa:salon-2');
    $this->context->forget();
    $before = dx_counts();

    $event = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute'], 'acct_1DisputeOther0002'));

    expect(dx_state($event))->toBe('ignored')
        ->and(dx_counts())->toBe($before);
});

it('B1: a visszakérdezett vita más világból, más pénznemben vagy a fizetésnél nagyobb összeggel jön — semmi nem íródik, az esemény elbukik', function (array $overrides) {
    $before = dx_counts();
    $this->disputeRead = dx_fixture('dispute_needs_response', $overrides);

    $event = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_state($event))->toBe('failed')
        ->and(dx_counts())->toBe($before);
})->with([
    'más világ' => [['livemode' => true]],
    'más pénznem' => [['currency' => 'eur', 'amount' => 3000]],
    'nagyobb összeg' => [['amount' => 3000100]],
]);

it('a tárolt esemény-törzsben nincs vita-bizonyíték (vendég neve, e-mail, cím, IP)', function () {
    $event = dx_deliver(dx_event('charge.dispute.created', dx_fixture('dispute_needs_response')));

    $stored = (string) DB::table('gateway_events')->where('id', $event)->value('payload');

    expect($stored)->not->toContain('guest@example.com')
        ->and($stored)->not->toContain('Teszt Vendég')
        ->and($stored)->not->toContain('Példa utca')
        ->and($stored)->not->toContain('203.0.113.7');
});

it('review B2: a megkeresés (warning_under_review) chargebackké eszkalálódik — needs_response, a valódi határidővel, és egy második merchant_payment.disputed inquiry=false-szal', function () {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'warning_under_review', 'evidence_details' => ['due_by' => null], 'balance_transactions' => []]);
    $first = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    $this->disputeRead = dx_fixture('dispute_needs_response');
    $second = dx_deliver(dx_event('charge.dispute.updated', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    $dispute = dx_disputes()[0];
    $out = dx_outbox('merchant_payment.disputed');

    expect([dx_state($first), dx_state($second)])->toBe(['processed', 'processed'])
        ->and($dispute->status)->toBe('needs_response')
        ->and((bool) $dispute->is_inquiry)->toBeFalse()
        ->and(Carbon::parse($dispute->evidence_due_by)->getTimestamp())->toBe(1798243200)
        ->and($out)->toHaveCount(2)
        ->and([$out[0]['inquiry'], $out[1]['inquiry']])->toBe([true, false])
        ->and($out[1]['evidence_due_by'])->toBe('2026-12-26T00:00:00+00:00');

    // The escalation is announced once, however often its event comes.
    dx_deliver(dx_event('charge.dispute.updated', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));
    expect(dx_outbox('merchant_payment.disputed'))->toHaveCount(2);
});

it('review B2: egy chargeback nem válhat vissza megkereséssé, és lezárt vita sem nyílik újra', function () {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'under_review']);
    dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'warning_needs_response']);
    $event = dx_deliver(dx_event('charge.dispute.updated', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_state($event))->toBe('failed')
        ->and(dx_disputes()[0]->status)->toBe('under_review');
});

it('review B2: a lezáró esemény érkezik előbb — a visszakérdezés a mai állapotot adja, a késve jövő created semmit nem ír át', function () {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'lost']);

    $closed = dx_deliver(dx_event('charge.dispute.closed', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));
    $created = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect([dx_state($closed), dx_state($created)])->toBe(['processed', 'processed'])
        ->and(dx_disputes())->toHaveCount(1)
        ->and(dx_disputes()[0]->status)->toBe('lost')
        ->and(dx_outbox('merchant_payment.disputed'))->toHaveCount(1)
        ->and(dx_outbox('merchant_dispute.closed'))->toHaveCount(1);
});

it('review B2: ismeretlen vita-állapot (prevented) — az esemény elbukik egy riasztással, nem próbálkozik a végtelenségig', function () {
    $this->disputeRead = dx_fixture('dispute_needs_response', ['status' => 'prevented']);
    Log::spy();

    $event = dx_deliver(dx_event('charge.dispute.created', ['id' => 'du_1DisputeAlpha0001', 'object' => 'dispute']));

    expect(dx_state($event))->toBe('failed')
        ->and(dx_disputes())->toBe([]);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'dispute'))->once();
});

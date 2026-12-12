<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/*
 * Connect V4b (ADR 0012 2., 12.3, 14. (a)): off-session terhelés a vendég
 * mentett kártyájára, a merchant fiókján. Mandátum merchantonként, céllal és
 * plafonnal; minden elutasítás az első írás előtt. Hitelesítési igény:
 * `requires_action` a ventPay saját `/r/` linkjével, csendes újrapróbálás
 * nincs. A kimenő kulcs a rekordból jön (`merchant-payment:<id>:charge`).
 */

const MO_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'mo-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a

    $scopes = explode(' ', MO_SCOPES);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => $scopes, 'customer_ref_prefix' => 'vlive', 'livemode' => true]);
    $this->context->forget();

    $this->merchant = mo_merchant('vemoa:salon_1');
    $this->otherMerchant = mo_merchant('vemoa:salon_2');
    [$this->guest, $this->card] = mo_saved_card($this->merchant, 'vemoa:guest_1');
});

function mo_headers(string $client = 'vemoa', string $scope = MO_SCOPES): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => $scope,
    ])), 'Accept' => 'application/json'];
}

function mo_merchant(string $ref, string $client = 'vemoa', Mode $mode = Mode::Test): string
{
    $id = (string) test()->withHeaders(mo_headers($client) + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson('/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    mo_as_tenant(fn () => DB::table('merchants')->where('id', $id)->update(['status' => 'active', 'charges_enabled' => true]), $mode);

    return $id;
}

function mo_as_tenant(callable $read, Mode $mode = Mode::Test): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, $mode);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

/**
 * A guest's card saved at a merchant with a mandate, as V4a's read-back
 * records it.
 *
 * @param  list<string>  $purposes
 * @return array{0: string, 1: string} the customer's and the card's ids
 */
function mo_saved_card(string $merchant, string $customerRef, array $purposes = ['balance', 'pass'], int $max = 50000, string $currency = 'HUF', Mode $mode = Mode::Test, ?int $perDay = null): array
{
    return mo_as_tenant(function () use ($merchant, $customerRef, $purposes, $max, $currency, $mode, $perDay) {
        $customers = app(Customers::class);
        $customer = $customers->findByExternalRef($customerRef) ?? $customers->create($customerRef, null, $customerRef);
        $now = Carbon::now();
        $live = $mode->isLive();
        $tenant = test()->tenant->id;

        if (! DB::table('merchant_customers')->where('merchant_id', $merchant)->where('customer_id', $customer->id)->exists()) {
            DB::table('merchant_customers')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'livemode' => $live, 'merchant_id' => $merchant,
                'customer_id' => $customer->id, 'provider_reference' => 'null_cus_'.Str::random(12),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $mandate = (string) Str::uuid();
        DB::table('merchant_mandates')->insert([
            'id' => $mandate, 'tenant_id' => $tenant, 'livemode' => $live, 'merchant_id' => $merchant,
            'customer_id' => $customer->id, 'text_version' => 'salon-2026-12', 'text' => 'A szalon terhelheti a kártyát.',
            'purposes' => json_encode($purposes), 'max_amount_minor' => $max, 'currency' => $currency,
            'accepted_at' => $now, 'accepted_country' => null, 'created_at' => $now, 'updated_at' => $now,
        ] + ($perDay === null ? [] : ['max_charges_per_day' => $perDay]));

        $card = (string) Str::uuid();
        DB::table('merchant_payment_methods')->insert([
            'id' => $card, 'tenant_id' => $tenant, 'livemode' => $live, 'merchant_id' => $merchant,
            'customer_id' => $customer->id, 'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card',
            'brand' => 'visa', 'last4' => '4242', 'exp_month' => 12, 'exp_year' => 2030,
            'provider_reference' => 'null_pm_'.Str::random(12), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return [$customer->id, $card];
    }, $mode);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mo_body(array $overrides = []): array
{
    return $overrides + [
        'merchant' => test()->merchant,
        'customer_ref' => 'vemoa:guest_1',
        'amount' => ['amount_minor' => 30000, 'currency' => 'HUF'],
        'purpose' => 'balance',
        'off_session' => true,
        'payment_method' => test()->card,
        'success_url' => 'https://vemoa.test/booking/1/paid',
        'cancel_url' => 'https://vemoa.test/booking/1',
        'metadata' => ['external_ref' => 'booking_1'],
    ];
}

function mo_post(array $body, string $client = 'vemoa', ?string $key = null)
{
    return test()->withHeaders(mo_headers($client) + ['Idempotency-Key' => $key ?? 'mo-'.Str::random(12)])
        ->postJson('/v1/merchant-payments', $body);
}

function mo_scripted(): ScriptedGateway
{
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    return $gateway;
}

/**
 * What the provider answered a charge with, in its place.
 */
function mo_answer(MerchantChargeRequest $request, MerchantIntentState $state, ?GatewayFailure $failure = null, string $reference = 'null_mpi_scripted'): MerchantIntentReadback
{
    return new MerchantIntentReadback(
        reference: $reference,
        accountReference: $request->accountReference,
        livemode: false,
        state: $state,
        amount: $request->amount,
        chargeReference: $state === MerchantIntentState::Succeeded ? 'null_mch_scripted' : null,
        failure: $failure,
    );
}

/**
 * @return array{payments: int, customers: int, audits: int, outbox: int}
 */
function mo_counts(Mode $mode = Mode::Test): array
{
    return mo_as_tenant(fn () => [
        'payments' => DB::table('merchant_payments')->count(),
        'customers' => DB::table('customers')->count(),
        'audits' => DB::table('audit_logs')->count(),
        'outbox' => DB::table('outbox_events')->count(),
    ], $mode);
}

function mo_outbox(string $name): array
{
    return mo_as_tenant(fn () => array_map(
        fn (object $row): array => json_decode((string) $row->payload, true),
        DB::table('outbox_events')->where('name', $name)->orderBy('id')->get()->all(),
    ));
}

it('off-session terhelés a mentett kártyára: succeeded, a kártyával, kimenő eseménnyel; a kulcs a rekordból jön', function () {
    $gateway = mo_scripted();

    $response = mo_post(mo_body(), key: 'caller-key')->assertCreated()
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.off_session', true)
        ->assertJsonPath('data.payment_method.id', $this->card)
        ->assertJsonPath('data.payment_method.last4', '4242')
        ->assertJsonPath('data.next_action', null)
        ->assertJsonPath('data.failure_code', null);

    $id = (string) $response->json('data.id');
    $row = mo_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->first());

    expect($gateway->connectKeys)->toBe(["merchant-payment:{$id}:charge"])
        ->and($row->intent_reference)->toStartWith('null_mpi_')
        ->and($row->charge_reference)->toStartWith('null_mch_')
        ->and($row->account_reference)->not->toBeNull()
        ->and($row->payment_method_id)->toBe($this->card)
        ->and(psp_leaks((string) $response->getContent()))->toBe([]);

    expect(mo_outbox('merchant_payment.succeeded'))->toHaveCount(1)
        ->and(mo_outbox('merchant_payment.succeeded')[0])->toMatchArray(['merchant_payment_id' => $id, 'purpose' => 'balance', 'amount_minor' => 30000, 'customer_ref' => 'vemoa:guest_1']);
});

it('ugyanazzal az Idempotency-Key-jel a megismételt kérés ugyanazt adja, egyetlen terheléssel', function () {
    $gateway = mo_scripted();

    $first = mo_post(mo_body(), key: 'same')->assertCreated();
    $second = mo_post(mo_body(), key: 'same')->assertCreated();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($gateway->connectKeys)->toHaveCount(1)
        ->and(mo_counts()['payments'])->toBe(1);
});

it('elutasítások az első írás előtt: idegen, másik vendég, másik merchant, leválasztott vagy nem létező kártya → 422 unknown-reference', function (Closure $card, string $customerRef) {
    [, $foreignGuestCard] = mo_saved_card($this->merchant, 'vemoa:guest_2');
    [, $otherMerchantCard] = mo_saved_card($this->otherMerchant, 'vemoa:guest_1');
    [, $detached] = mo_saved_card($this->merchant, 'vemoa:guest_1');
    mo_as_tenant(fn () => DB::table('merchant_payment_methods')->where('id', $detached)->update(['detached_at' => Carbon::now()]));
    $before = mo_counts();

    mo_post(mo_body(['payment_method' => $card($foreignGuestCard, $otherMerchantCard, $detached), 'customer_ref' => $customerRef]))
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');

    expect(mo_counts())->toBe($before);
})->with([
    'másik vendég kártyája' => [fn ($foreign, $other, $detached) => $foreign, 'vemoa:guest_1'],
    'ugyanaz a vendég, másik merchant kártyája' => [fn ($foreign, $other, $detached) => $other, 'vemoa:guest_1'],
    'leválasztott kártya' => [fn ($foreign, $other, $detached) => $detached, 'vemoa:guest_1'],
    'nem létező kártya' => [fn () => (string) Str::uuid(), 'vemoa:guest_1'],
    'ismeretlen vendég — és nem jön létre' => [fn () => test()->card, 'vemoa:nobody'],
    'más app vendége' => [fn () => test()->card, 'other:guest_1'],
]);

it('mandátum: visszavont → 422 mandate-required; más cél, a plafon fölött vagy más pénznemben → 422 mandate-exceeded; semmi nem íródik', function (array $body, string $problem, ?Closure $prepare) {
    if ($prepare !== null) {
        $prepare();
    }
    $before = mo_counts();

    mo_post(mo_body($body))->assertStatus(422)->assertJsonPath('type', "https://ventpay.app/problems/{$problem}");

    expect(mo_counts())->toBe($before);
})->with([
    'visszavont mandátum' => [[], 'mandate-required', fn () => mo_as_tenant(fn () => DB::table('merchant_mandates')->update(['revoked_at' => Carbon::now()]))],
    'a mandátum nem erre a célra szól' => [['purpose' => 'deposit'], 'mandate-exceeded', null],
    'a plafon fölött' => [['amount' => ['amount_minor' => 50001, 'currency' => 'HUF']], 'mandate-exceeded', null],
    'más pénznem' => [['amount' => ['amount_minor' => 100, 'currency' => 'EUR']], 'mandate-exceeded', null],
]);

it('a plafon pontosan kimeríthető', function () {
    mo_post(mo_body(['amount' => ['amount_minor' => 50000, 'currency' => 'HUF']]))->assertCreated()->assertJsonPath('data.status', 'succeeded');
});

it('az off-session mezők együtt járnak, és mentéssel nem keverhetők', function (array $body, string $field) {
    mo_post(mo_body($body))->assertStatus(422)->assertJsonValidationErrors([$field]);
    expect(mo_counts()['payments'])->toBe(0);
})->with([
    'off_session kártya nélkül' => [['payment_method' => null], 'payment_method'],
    'kártya off_session nélkül' => [['off_session' => false], 'payment_method'],
    'off_session mentéssel' => [['save_payment_method_for' => 'off_session', 'mandate' => ['text_version' => 'v1', 'text' => 'x', 'purposes' => ['balance'], 'max_amount' => ['amount_minor' => 1, 'currency' => 'HUF']]], 'save_payment_method_for'],
    'off_session mandátummal' => [['mandate' => ['text_version' => 'v1', 'text' => 'x', 'purposes' => ['balance'], 'max_amount' => ['amount_minor' => 1, 'currency' => 'HUF']]], 'mandate'],
]);

it('hitelesítési igény: 201 requires_action a ventPay saját action_url-jével, egyetlen terheléssel, a hosztolt oldal a merchant fiókján', function () {
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => mo_answer($r, MerchantIntentState::RequiresAction, GatewayFailure::AuthenticationRequired);
    $checkouts = [];
    $gateway->onMerchantCheckout = function (MerchantCheckoutRequest $r) use (&$checkouts) {
        $checkouts[] = $r;

        return new MerchantCheckoutSession('null_mcs_recovery', 'https://checkout.null.invalid/null_mcs_recovery', Carbon::now()->addDay());
    };

    $response = mo_post(mo_body())->assertCreated()
        ->assertJsonPath('data.status', 'requires_action')
        ->assertJsonPath('data.next_action.type', 'authenticate')
        ->assertJsonPath('data.next_action.redirect_url', null);

    $id = (string) $response->json('data.id');
    $actionUrl = (string) $response->json('data.next_action.action_url');

    expect($actionUrl)->toStartWith(rtrim((string) config('app.url'), '/').'/r/')
        ->and($gateway->connectKeys)->toBe(["merchant-payment:{$id}:charge", "merchant-payment:{$id}:checkout:1"])
        ->and($checkouts)->toHaveCount(1)
        ->and($checkouts[0]->saveCard)->toBeFalse()
        ->and($checkouts[0]->amount->amountMinor)->toBe(30000)
        ->and($checkouts[0]->successUrl)->toBe('https://vemoa.test/booking/1/paid');

    $token = substr($actionUrl, strrpos($actionUrl, '/') + 1);
    $this->get('/r/'.$token)->assertStatus(302)->assertHeader('Location', 'https://checkout.null.invalid/null_mcs_recovery');

    $events = mo_outbox('merchant_payment.requires_action');
    expect($events)->toHaveCount(1)
        ->and($events[0])->toMatchArray(['merchant_payment_id' => $id, 'status' => 'requires_action', 'action_url' => $actionUrl, 'customer_ref' => 'vemoa:guest_1', 'merchant_ref' => 'vemoa:salon_1'])
        ->and(mo_outbox('merchant_payment.failed'))->toBe([]);
});

it('elutasított kártya: 402 payment-declined, a fizetés failed ventPay-hibakóddal, és merchant_payment.failed megy ki', function () {
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => mo_answer($r, MerchantIntentState::Failed, GatewayFailure::InsufficientFunds);

    $response = mo_post(mo_body())->assertStatus(402)
        ->assertJsonPath('type', 'https://ventpay.app/problems/payment-declined')
        ->assertJsonPath('failure_code', 'insufficient_funds');

    $row = mo_as_tenant(fn () => DB::table('merchant_payments')->first());
    expect($response->json('instance'))->toBe('/v1/merchant-payments/'.$row->id)
        ->and($row->status)->toBe('failed')
        ->and($row->failure_code)->toBe('insufficient_funds')
        ->and(mo_outbox('merchant_payment.failed'))->toHaveCount(1)
        ->and($gateway->connectKeys)->toHaveCount(1);
});

it('a szolgáltató érdemi elutasítása (fizetési szándék nélkül) is 402, failed — csendes újrapróbálás nélkül', function () {
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn () => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::RequestRejected);

    mo_post(mo_body())->assertStatus(402)->assertJsonPath('failure_code', 'other');

    expect(mo_as_tenant(fn () => DB::table('merchant_payments')->value('status')))->toBe('failed')
        ->and($gateway->connectKeys)->toHaveCount(1);
});

it('ismeretlen kimenetel (nincs válasz): 201 processing, a kulcs megjegyezve — a megismételt kérés nem terhel újra', function () {
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');

    $first = mo_post(mo_body(), key: 'in-doubt')->assertCreated()->assertJsonPath('data.status', 'processing');
    mo_post(mo_body(), key: 'in-doubt')->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));

    expect($gateway->connectKeys)->toHaveCount(1)
        ->and(mo_counts()['payments'])->toBe(1)
        ->and(mo_as_tenant(fn () => DB::table('merchant_payments')->value('intent_reference')))->toBeNull();
});

it('S5: ha a sikeres terhelés után a hivatkozás rögzítése bukik, a fizetés processing marad (a söprögető rendezi), nem 500 és nem canceled', function () {
    $gateway = mo_scripted();
    // The same intent twice: the second payment cannot store it.
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => mo_answer($r, MerchantIntentState::Succeeded, reference: 'null_mpi_the_same_one');
    // Two charges on one mandate in a day (#161 allows one by default).
    mo_as_tenant(fn () => DB::table('merchant_mandates')->update(['max_charges_per_day' => 2]));
    Log::spy();

    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'succeeded');
    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'processing');

    expect(mo_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))->toEqualCanonicalizing(['succeeded', 'processing']);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'after the provider charged'))->once();
});

it('B1: a visszajött összeg vagy világ eltér — semmi nem rendeződik, a fizetés processing marad és riaszt', function () {
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => new MerchantIntentReadback('null_mpi_odd', $r->accountReference, true, MerchantIntentState::Succeeded, $r->amount, null, null);
    Log::spy();

    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'processing');

    expect(mo_outbox('merchant_payment.succeeded'))->toBe([]);
    Log::shouldHaveReceived('critical')->once();
});

it('éles világban a Connect kapcsolója nélkül 409 connect-not-live, és semmi nem íródik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $live = mo_merchant('vlive:salon_1', 'vemoa-live', Mode::Live);
    [, $card] = mo_saved_card($live, 'vlive:guest_1', mode: Mode::Live);
    config()->set('ventpay.live.connect', false);
    allow_return_origins($this->tenant->id, mode: Mode::Live); // V5a
    $before = mo_counts(Mode::Live);

    mo_post(mo_body(['merchant' => $live, 'customer_ref' => 'vlive:guest_1', 'payment_method' => $card]), 'vemoa-live')
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');

    expect(mo_counts(Mode::Live))->toBe($before);
});

/*
 * HUMAN-QUEUE #161 — TULAJDONOSI DÖNTÉS (Tamás, 2026-12-12): (b) napi
 * darabszám-korlát mandátumonként, alapértelmezés 1. A nap a budapesti
 * naptári nap. Ami nem bukott el (failed / canceled / expired), az számít.
 * A túllépés 422 mandate-exceeded, a szolgáltató hívása és bármilyen írás előtt.
 */
it('#161: alapból napi egy terhelés mandátumonként — a második ugyanazon a napon 422 mandate-exceeded, írás és hívás nélkül', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'Europe/Budapest'));
    $gateway = mo_scripted();

    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'succeeded');
    $before = mo_counts();

    Carbon::setTestNow(Carbon::parse('2026-12-12 21:00:00', 'Europe/Budapest'));
    mo_post(mo_body(['amount' => ['amount_minor' => 100, 'currency' => 'HUF']]))
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/mandate-exceeded');

    expect(mo_counts())->toBe($before)
        ->and($gateway->connectKeys)->toHaveCount(1);

    Carbon::setTestNow();
});

it('#161: a mandátum saját napi korlátja (3) pontosan kimeríthető, a negyedik terhelés 422', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $card] = mo_saved_card($this->merchant, 'vemoa:guest_1', perDay: 3);
    mo_scripted();

    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['payment_method' => $card, 'amount' => ['amount_minor' => 1000 * $n, 'currency' => 'HUF']]))->assertCreated();
    }

    mo_post(mo_body(['payment_method' => $card]))->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/mandate-exceeded');

    Carbon::setTestNow();
});

it('#161: az elbukott terhelés nem számít — utána ugyanazon a napon még terhelhető', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    $gateway = mo_scripted();
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $request) => mo_answer($request, MerchantIntentState::Failed, GatewayFailure::InsufficientFunds);

    mo_post(mo_body())->assertStatus(402);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'succeeded');

    Carbon::setTestNow();
});

it('#161: a nap a budapesti naptári nap, nem az UTC-é — 23:30 és éjfél után 00:10 két külön nap', function () {
    // 2026-12-12 23:30 Budapest = 22:30Z; 2026-12-13 00:10 Budapest = 23:10Z — UTC szerint ugyanaz a nap.
    Carbon::setTestNow(Carbon::parse('2026-12-12 23:30:00', 'Europe/Budapest'));
    mo_scripted();
    mo_post(mo_body())->assertCreated();

    Carbon::setTestNow(Carbon::parse('2026-12-13 00:10:00', 'Europe/Budapest'));
    mo_post(mo_body())->assertCreated();

    // Ugyanaz a budapesti nap (13.) este — a 00:10-es terhelés után már 422.
    Carbon::setTestNow(Carbon::parse('2026-12-13 23:50:00', 'Europe/Budapest'));
    mo_post(mo_body())->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/mandate-exceeded');

    Carbon::setTestNow();
});

it('#161: a korlát mandátumonként számol — egy másik vendég vagy másik mandátum terhelése nem fogyasztja', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $otherGuestCard] = mo_saved_card($this->merchant, 'vemoa:guest_2');
    mo_scripted();

    mo_post(mo_body(['customer_ref' => 'vemoa:guest_2', 'payment_method' => $otherGuestCard]))->assertCreated();
    mo_post(mo_body())->assertCreated();

    Carbon::setTestNow();
});

it('#161: a számlálás a mandátum sorának zárolása alatt fut (SELECT … FOR UPDATE), hogy két egyidejű terhelés ne férjen be', function () {
    mo_scripted();
    DB::enableQueryLog();

    mo_post(mo_body())->assertCreated();

    $locks = array_filter(DB::getQueryLog(), fn (array $q): bool => str_contains($q['query'], 'merchant_mandates') && str_contains(strtolower($q['query']), 'for update'));
    DB::disableQueryLog();

    expect($locks)->not->toBeEmpty();
});

it('#161 review: ugyanazzal a kulccsal versenyző kérés a zár után újra keresi a rekordot — a már meglévő terhelést kapja, nem 422-t', function () {
    $gateway = mo_scripted();

    // The repository, passed through — until the race is armed. Bound before
    // the first request: the router keeps the controller it built.
    $real = app(MerchantPayments::class);
    $payments = Mockery::mock(MerchantPayments::class);
    foreach ((new ReflectionClass(MerchantPayments::class))->getMethods() as $method) {
        $name = $method->getName();
        if ($name !== 'findByRequestKey') {
            $payments->shouldReceive($name)->andReturnUsing(fn (...$args) => $real->{$name}(...$args));
        }
    }
    $race = null;
    $payments->shouldReceive('findByRequestKey')->andReturnUsing(function (string $requestKey) use ($real, &$race) {
        if ($race !== null) {
            // The other request's row lands right after this pre-check —
            // before this request takes the mandate's lock.
            $race();
            $race = null;

            return null;
        }

        return $real->findByRequestKey($requestKey);
    });
    app()->scoped(MerchantPayments::class, fn () => $payments);

    $id = (string) mo_post(mo_body(), key: 'race-key')->assertCreated()->json('data.id');

    $key = mo_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->value('request_key'));
    mo_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->update(['request_key' => null]));
    // The key's claim expired, so the middleware lets the request through.
    mo_as_tenant(fn () => DB::table('idempotency_keys')->update(['expires_at' => Carbon::now()->subHour()]));
    $landed = false;
    $race = function () use ($id, $key, &$landed): void {
        DB::table('merchant_payments')->where('id', $id)->update(['request_key' => $key]);
        $landed = true;
    };

    mo_post(mo_body(), key: 'race-key')->assertCreated()->assertJsonPath('data.id', $id);

    expect($landed)->toBeTrue()
        ->and($gateway->connectKeys)->toHaveCount(1)
        ->and(mo_counts()['payments'])->toBe(1);
});

/*
 * HUMAN-QUEUE #168 — TULAJDONOSI DÖNTÉS (Tamás, 2026-12-12): igen, napi 3
 * elbukott kísérlet. Mandátumonként, a budapesti naptári napon legfeljebb
 * három elbukott off-session terhelés; a negyedik kísérlet 422
 * mandate-exceeded (`reason: failed_attempts`), a szolgáltató hívása és
 * bármilyen írás előtt. A sikeres terhelések napi korlátjától (#161) független.
 */
function mo_fail_charges(ScriptedGateway $gateway): void
{
    // Each declined attempt is its own intent at the provider.
    $gateway->onMerchantCharge = fn (MerchantChargeRequest $request) => mo_answer($request, MerchantIntentState::Failed, GatewayFailure::InsufficientFunds, 'null_mpi_declined_'.bin2hex(random_bytes(6)));
}

it('#168: három elbukott kísérlet után a negyedik 422 mandate-exceeded (failed_attempts), hívás és írás nélkül', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    $gateway = mo_scripted();
    mo_fail_charges($gateway);

    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['amount' => ['amount_minor' => 1000 * $n, 'currency' => 'HUF']]))->assertStatus(402);
    }
    $before = mo_counts();
    $calls = count($gateway->connectKeys);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body())
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/mandate-exceeded')
        ->assertJsonPath('reason', 'failed_attempts');

    expect(mo_counts())->toBe($before)
        ->and($gateway->connectKeys)->toHaveCount($calls);

    Carbon::setTestNow();
});

it('#168: két elbukott kísérlet még nem zár — a harmadik próba elmegy, és sikerülhet', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    $gateway = mo_scripted();
    mo_fail_charges($gateway);

    mo_post(mo_body())->assertStatus(402);
    mo_post(mo_body())->assertStatus(402);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body())->assertCreated()->assertJsonPath('data.status', 'succeeded');

    Carbon::setTestNow();
});

it('#168: a tegnapi (budapesti nap szerinti) elbukott kísérletek nem számítanak', function () {
    // 23:30 Budapest = 22:30Z: UTC szerint ugyanaz a nap, mint a másnapi 00:10.
    Carbon::setTestNow(Carbon::parse('2026-12-12 23:30:00', 'Europe/Budapest'));
    $gateway = mo_scripted();
    mo_fail_charges($gateway);
    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body())->assertStatus(402);
    }

    Carbon::setTestNow(Carbon::parse('2026-12-13 00:10:00', 'Europe/Budapest'));
    $gateway->onMerchantCharge = null;
    mo_post(mo_body())->assertCreated();

    Carbon::setTestNow();
});

it('#168: mandátumonként számol — egy másik vendég elbukott kísérletei ezt a mandátumot nem zárják', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $otherGuestCard] = mo_saved_card($this->merchant, 'vemoa:guest_2');
    $gateway = mo_scripted();
    mo_fail_charges($gateway);
    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['customer_ref' => 'vemoa:guest_2', 'payment_method' => $otherGuestCard]))->assertStatus(402);
    }

    $gateway->onMerchantCharge = null;
    mo_post(mo_body())->assertCreated();

    Carbon::setTestNow();
});

it('#168: a határ a konfigurációból jön (connect.mandate_failed_attempts_per_day)', function () {
    config(['ventpay.connect.mandate_failed_attempts_per_day' => 1]);
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    $gateway = mo_scripted();
    mo_fail_charges($gateway);

    mo_post(mo_body())->assertStatus(402);
    mo_post(mo_body())->assertStatus(422)->assertJsonPath('reason', 'failed_attempts');

    Carbon::setTestNow();
});

it('#168: a sikeres terhelések napi korlátja (#161) változatlanul a saját okával utasít el', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    mo_scripted();

    mo_post(mo_body())->assertCreated();
    mo_post(mo_body())->assertStatus(422)->assertJsonPath('reason', 'daily_charges');

    Carbon::setTestNow();
});

/*
 * #168 review: a még folyamatban lévő kísérlet (processing,
 * requires_payment_method) is beleszámít az elbukottak közé, így egy
 * egyidejű sorozat sem visz háromnál több elutasítást a szolgáltatóhoz.
 */
function mo_set_attempt_states(array $states): void
{
    mo_as_tenant(function () use ($states) {
        $ids = DB::table('merchant_payments')->where('off_session', true)->orderBy('created_at')->pluck('id')->all();
        foreach ($states as $i => $state) {
            DB::table('merchant_payments')->where('id', $ids[$i])->update(['status' => $state]);
        }
    });
}

it('#168 review: folyamatban lévő kísérletek az elbukottakkal együtt számítanak — 1 processing + 1 requires_payment_method + 1 failed után 422 failed_attempts', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $card] = mo_saved_card($this->merchant, 'vemoa:guest_9', perDay: 10);
    $gateway = mo_scripted();
    mo_fail_charges($gateway);
    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))->assertStatus(402);
    }
    mo_set_attempt_states(['processing', 'requires_payment_method', 'failed']);
    $calls = count($gateway->connectKeys);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))
        ->assertStatus(422)->assertJsonPath('reason', 'failed_attempts');
    expect($gateway->connectKeys)->toHaveCount($calls);

    Carbon::setTestNow();
});

it('#168 review: a megszakított vagy lejárt kísérlet nem számít — 3 canceled/expired után még terhelhető', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $card] = mo_saved_card($this->merchant, 'vemoa:guest_9', perDay: 10);
    $gateway = mo_scripted();
    mo_fail_charges($gateway);
    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))->assertStatus(402);
    }
    mo_set_attempt_states(['canceled', 'expired', 'canceled']);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))->assertCreated();

    Carbon::setTestNow();
});

it('#168 review: a requires_action kísérlet nem számít az elbukottak közé', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', 'Europe/Budapest'));
    [, $card] = mo_saved_card($this->merchant, 'vemoa:guest_9', perDay: 10);
    $gateway = mo_scripted();
    mo_fail_charges($gateway);
    foreach ([1, 2, 3] as $n) {
        mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))->assertStatus(402);
    }
    mo_set_attempt_states(['requires_action', 'failed', 'failed']);

    $gateway->onMerchantCharge = null;
    mo_post(mo_body(['customer_ref' => 'vemoa:guest_9', 'payment_method' => $card]))->assertCreated();

    Carbon::setTestNow();
});

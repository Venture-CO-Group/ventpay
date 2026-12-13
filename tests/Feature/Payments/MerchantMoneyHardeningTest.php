<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundReadback;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V4b, a review javításai: a folyamat közben elhaló hívás nem vezet
 * kettős terheléshez (a rekord a hívás előtt `processing`, és a /v1 kulcs a
 * rekordhoz kötött); a lopott vagy csalárd kártya azonnal leválik; a
 * válasz UTÁN elbukó saját lépés parkol, nem töröl; a söprögető nem terhel
 * újra, amit a mandátum már nem fed, és ami emberre vár, azt egyszer jelzi.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'hx-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', MR_SCOPES), 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => explode(' ', MR_SCOPES), 'customer_ref_prefix' => 'other']);
    $this->context->forget();

    $this->inner = app(NullGateway::class);
    $this->gateway = new ScriptedGateway($this->inner);
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->card = mr_saved_card($this->merchant, 'vemoa:guest_1');
});

afterEach(fn () => Carbon::setTestNow());

function hx_charge(array $overrides = [], ?string $key = null, string $client = 'vemoa')
{
    return test()->withHeaders(mr_headers($client) + ['Idempotency-Key' => $key ?? 'hx-'.Str::random(12)])
        ->postJson('/v1/merchant-payments', $overrides + [
            'merchant' => test()->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => 'balance',
            'amount' => ['amount_minor' => 30000, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => test()->card,
            'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
        ]);
}

function hx_row(string $table, string $id): object
{
    return mr_as_tenant(fn () => DB::table($table)->where('id', $id)->first());
}

function hx_count(string $table): int
{
    return mr_as_tenant(fn () => DB::table($table)->count());
}

/** @return list<string> */
function hx_charge_keys(): array
{
    return array_values(array_filter(test()->gateway->connectKeys, fn (string $k) => str_starts_with($k, 'merchant-payment:') && str_ends_with($k, ':charge')));
}

function hx_answer(MerchantChargeRequest $r, MerchantIntentState $state, ?GatewayFailure $failure = null, string $reference = 'null_mpi_hx'): MerchantIntentReadback
{
    return new MerchantIntentReadback($reference, $r->accountReference, false, $state, $r->amount,
        $state === MerchantIntentState::Succeeded ? 'null_mch_hx' : null, $failure);
}

/**
 * As if the process holding the caller's key died mid-call: its claim was
 * never completed, and its lock ran out. On the SAME connection and tenant as
 * the middleware — the test's own transaction holds the row — and then
 * proven: the next request with the key is a takeover, not a memoised replay.
 */
function hx_claims_expire(): void
{
    $affected = mr_as_tenant(fn () => DB::table('idempotency_keys')->update([
        'response_status' => null,
        'response_body' => null,
        'response_headers' => null,
        'completed_at' => null,
        'locked_until' => Carbon::now()->subSecond(),
        'updated_at' => Carbon::now(),
    ]));

    expect($affected)->toBeGreaterThan(0)
        ->and(mr_as_tenant(fn () => DB::table('idempotency_keys')->whereNotNull('completed_at')->count()))->toBe(0);
}

function hx_huf(int $minor): Money
{
    return Money::of($minor, app(Currencies::class)->get('HUF'));
}

function hx_sweep(): array
{
    return mr_as_tenant(fn () => app(MerchantCharges::class)->sweep());
}

// ── B1 ───────────────────────────────────────────────────────────────────

it('B1: a rekord a szolgáltatói hívás ELŐTT véglegesítve processing, a fiókjával — egy elhaló folyamat után is a söprögetőé', function () {
    $seen = null;
    $this->gateway->onMerchantCharge = function (MerchantChargeRequest $r) use (&$seen) {
        $seen = [DB::transactionLevel(), DB::table('merchant_payments')->where('id', $r->paymentId)->first(['status', 'account_reference'])];

        return hx_answer($r, MerchantIntentState::Succeeded);
    };

    // The test's own wrapping transaction is the baseline: the charge path
    // must not hold one of its own open across the provider call.
    $baseline = DB::transactionLevel();
    hx_charge()->assertCreated()->assertJsonPath('data.status', 'succeeded');

    expect($seen[0])->toBe($baseline)
        ->and($seen[1]->status)->toBe('processing')
        ->and($seen[1]->account_reference)->not->toBeNull();
});

it('B1: a hívás közben elhaló folyamat után a /v1 kulccsal megismételt kérés UGYANAZT a rekordot kapja — új rekord és új szolgáltatói hívás nélkül', function () {
    $this->gateway->onMerchantCharge = fn () => throw new RuntimeException('the worker was killed');
    $first = hx_charge(key: 'crash-1')->assertCreated()->assertJsonPath('data.status', 'processing');
    hx_claims_expire();
    $this->gateway->onMerchantCharge = null;

    hx_charge(key: 'crash-1')->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));

    expect(hx_count('merchant_payments'))->toBe(1)
        ->and(hx_charge_keys())->toHaveCount(1);

    // And the sweeper settles it with the record's own key.
    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    hx_sweep();
    expect(hx_charge_keys())->toBe(array_fill(0, 2, 'merchant-payment:'.$first->json('data.id').':charge'))
        ->and(hx_row('merchant_payments', $first->json('data.id'))->status)->toBe('succeeded');
});

it('B1: a kulcs a hívóé — két app ugyanazzal a kulccsal a saját rekordját kapja, a másikét soha (terhelés és visszatérítés)', function () {
    $otherMerchant = mr_merchant('other:salon', 'other');
    $otherCard = mr_saved_card($otherMerchant, 'other:guest_1');

    $mine = (string) hx_charge(key: 'shared')->assertCreated()->json('data.id');
    hx_claims_expire();
    $theirs = (string) hx_charge(['merchant' => $otherMerchant, 'customer_ref' => 'other:guest_1', 'payment_method' => $otherCard], key: 'shared', client: 'other')
        ->assertCreated()->json('data.id');

    expect($theirs)->not->toBe($mine)
        ->and(hx_count('merchant_payments'))->toBe(2)
        ->and(hx_charge_keys())->toHaveCount(2);

    $myRefund = (string) mr_refund($mine, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']], key: 'r-shared')->assertCreated()->json('data.id');
    hx_claims_expire();
    $theirRefund = (string) mr_refund($theirs, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']], client: 'other', key: 'r-shared')->assertCreated()->json('data.id');

    expect($theirRefund)->not->toBe($myRefund)
        ->and(hx_count('merchant_refunds'))->toBe(2)
        ->and($this->gateway->merchantRefunds)->toHaveCount(2);
});

it('B1: visszatérítés — a megismételt kérés az elhalt hívás után ugyanazt a sort kapja, második kifizetés nélkül', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $this->gateway->onMerchantRefund = fn () => throw new RuntimeException('the worker was killed');
    $first = mr_refund($payment, ['amount' => ['amount_minor' => 10000, 'currency' => 'HUF']], key: 'refund-crash')->assertCreated()->assertJsonPath('data.status', 'pending');
    hx_claims_expire();
    $this->gateway->onMerchantRefund = null;

    mr_refund($payment, ['amount' => ['amount_minor' => 10000, 'currency' => 'HUF']], key: 'refund-crash')->assertCreated()->assertJsonPath('data.id', $first->json('data.id'));

    expect(hx_count('merchant_refunds'))->toBe(1)
        ->and($this->gateway->merchantRefunds)->toHaveCount(1);
});

// ── B2 ───────────────────────────────────────────────────────────────────

it('B2: lopott vagy csalárd kártya — azonnal leválik, a mandátum visszavonva, újra nem terhelhető', function (GatewayFailure $failure, bool $withIntent) {
    $this->gateway->onMerchantCharge = $withIntent
        ? fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::Failed, $failure)
        : fn () => throw GatewayCallFailed::because('charge a saved card', $failure);

    hx_charge()->assertStatus(402);

    $card = hx_row('merchant_payment_methods', $this->card);
    expect($card->detached_at)->not->toBeNull()
        ->and(hx_row('merchant_mandates', (string) $card->mandate_id)->revoked_at)->not->toBeNull()
        ->and(array_column($this->gateway->detached, 2))->toBe(["merchant-payment-method:{$this->card}:detach"]);

    $customer = (string) $card->customer_id;
    test()->withHeaders(mr_headers())->getJson("/v1/merchants/{$this->merchant}/customers/{$customer}/payment-methods")->assertOk()->assertJsonCount(0, 'data');
    hx_charge()->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');
})->with([
    'lopott, elutasítás' => [GatewayFailure::CardStolen, false],
    'csalárd, elutasítás' => [GatewayFailure::Fraudulent, false],
    'lopott, a szándékon' => [GatewayFailure::CardStolen, true],
    'csalárd, a szándékon' => [GatewayFailure::Fraudulent, true],
]);

it('B2: egy sima elutasítás NEM választja le a kártyát', function () {
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::InsufficientFunds);

    hx_charge()->assertStatus(402);

    expect(hx_row('merchant_payment_methods', $this->card)->detached_at)->toBeNull()
        ->and($this->gateway->detached)->toBe([]);
});

// ── S1, S3, S6 ───────────────────────────────────────────────────────────

it('S1: a söprögető visszajátszását a szolgáltató nem kártyás okkal elutasítja — parkol és emberre vár, nem failed', function () {
    Log::spy();
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');
    $id = (string) hx_charge()->assertCreated()->json('data.id');
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::because('charge a saved card', GatewayFailure::RequestRejected);

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    hx_sweep();
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    hx_sweep();

    $row = hx_row('merchant_payments', $id);
    expect($row->status)->toBe('processing')
        ->and($row->needs_attention_at)->not->toBeNull()
        ->and(hx_charge_keys())->toHaveCount(2);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'a person decides'))->once();
});

it('S3: a söprögető nem játssza vissza a terhelést, amit a mandátum már nem fed — emberre vár', function (Closure $change) {
    Log::spy();
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');
    $id = (string) hx_charge()->assertCreated()->json('data.id');
    mr_as_tenant(fn () => $change());

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    $counts = hx_sweep();

    expect($counts['replayed'])->toBe(0)
        ->and(hx_charge_keys())->toHaveCount(1)
        ->and(hx_row('merchant_payments', $id)->needs_attention_at)->not->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'a person decides'))->once();
})->with([
    'visszavont mandátum' => [fn () => DB::table('merchant_mandates')->update(['revoked_at' => Carbon::now()])],
    'leválasztott kártya' => [fn () => DB::table('merchant_payment_methods')->update(['detached_at' => Carbon::now()])],
    'a merchant nem terhelhet' => [fn () => DB::table('merchants')->update(['charges_enabled' => false])],
]);

// ── S2, S13 ──────────────────────────────────────────────────────────────

it('S2: a válasz utáni saját hiba parkol (processing, riasztás) — nem canceled', function () {
    Log::spy();
    $this->gateway->onMerchantCharge = fn () => throw new UnexpectedValueException('an amount the mapper cannot read');

    $id = (string) hx_charge()->assertCreated()->assertJsonPath('data.status', 'processing')->json('data.id');

    expect(hx_row('merchant_payments', $id)->status)->toBe('processing');
    Log::shouldHaveReceived('critical')->atLeast()->once();
});

it('S13: a ki sem ment kérés (GatewayRequestNotSent) canceled, a hívó hibát kap, és a kulcsa új kísérletre szabad', function () {
    $this->gateway->onMerchantCharge = fn () => throw new GatewayRequestNotSent('Not a customer reference of this provider.');

    hx_charge(key: 'not-sent')->assertStatus(500);
    expect(mr_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))->toBe(['canceled']);

    $this->gateway->onMerchantCharge = null;
    hx_charge(key: 'not-sent')->assertCreated()->assertJsonPath('data.status', 'succeeded');
    expect(hx_count('merchant_payments'))->toBe(2);
});

it('S13: visszatérítésnél a válasz utáni saját hiba pending, a ki sem ment kérés canceled', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    Log::spy();

    $this->gateway->onMerchantRefund = fn () => throw new UnexpectedValueException('after the answer');
    mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->assertJsonPath('data.status', 'pending');

    $this->gateway->onMerchantRefund = fn () => throw new GatewayRequestNotSent('not sent');
    mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertStatus(500);

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->orderBy('created_at')->orderBy('id')->pluck('status')->all()))
        ->toEqualCanonicalizing(['pending', 'canceled']);
    Log::shouldHaveReceived('critical')->atLeast()->once();
});

// ── S4, S7 ───────────────────────────────────────────────────────────────

it('S4: a hosztolt helyreállító oldal előtt az elutasított szándékot lezárja, saját kulccsal', function () {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::RequiresAction, GatewayFailure::AuthenticationRequired, 'null_mpi_sca');

    $id = (string) hx_charge()->assertCreated()->assertJsonPath('data.status', 'requires_action')->json('data.id');

    expect($this->gateway->intentCancels)->toHaveCount(1)
        ->and($this->gateway->intentCancels[0][1])->toBe('null_mpi_sca')
        ->and($this->gateway->intentCancels[0][2])->toBe("merchant-payment:{$id}:cancel-intent")
        ->and($this->gateway->sequence)->toBe(['cancel-intent', 'checkout']);
});

it('S7: ha a link kiadása bukik, a hosztolt oldal sem rögzül és esemény sem megy ki; a söprögető nyitja meg (opened)', function () {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::RequiresAction, GatewayFailure::AuthenticationRequired, 'null_mpi_sca');
    $real = app(ActionLinks::class);
    app()->instance(ActionLinks::class, new class implements ActionLinks
    {
        public function issue(string $paymentId, string $providerUrl, bool $singleUse = false, ?int $lifetimeMinutes = null): string
        {
            throw new RuntimeException('the link store is down');
        }

        public function resolve(string $token): string|false|null
        {
            return null;
        }
    });

    $id = (string) hx_charge()->assertCreated()->assertJsonPath('data.status', 'requires_action')->json('data.id');

    expect(hx_row('merchant_payments', $id)->checkout_reference)->toBeNull()
        ->and(mr_as_tenant(fn () => DB::table('outbox_events')->where('name', 'merchant_payment.requires_action')->count()))->toBe(0);

    app()->instance(ActionLinks::class, $real);
    // The charge service is request-scoped; the next run builds a new one.
    app()->forgetScopedInstances();
    $counts = hx_sweep();

    expect($counts['opened'])->toBe(1)
        ->and(hx_row('merchant_payments', $id)->checkout_reference)->not->toBeNull()
        ->and(mr_as_tenant(fn () => DB::table('outbox_events')->where('name', 'merchant_payment.requires_action')->count()))->toBe(1);
});

it('S6: a meg nem nyíló helyreállító oldal egy nap után emberre vár, és a söprögető nem próbálja tovább', function () {
    Log::spy();
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::RequiresAction, GatewayFailure::AuthenticationRequired, 'null_mpi_sca');
    $this->gateway->onMerchantCheckout = fn () => throw GatewayCallFailed::unanswered('open a merchant checkout');
    $id = (string) hx_charge()->assertCreated()->json('data.id');

    Carbon::setTestNow(Carbon::now()->addHours(24));
    expect(hx_sweep())->toMatchArray(['attention' => 1, 'failed' => 0]);
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    expect(hx_sweep())->toMatchArray(['opened' => 0, 'attention' => 0, 'failed' => 0]);

    expect(hx_row('merchant_payments', $id)->needs_attention_at)->not->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'a person decides'))->once();
});

// ── S5 ───────────────────────────────────────────────────────────────────

it('S5: a szolgáltatói leválasztás hibáját a söprögető ugyanazzal a kulccsal pótolja', function () {
    $guest = (string) hx_row('merchant_payment_methods', $this->card)->customer_id;
    $this->gateway->onDetach = fn () => throw GatewayCallFailed::unanswered('detach a saved card');

    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'del'])
        ->deleteJson("/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods/{$this->card}")->assertNoContent();
    expect(hx_row('merchant_payment_methods', $this->card)->provider_detached_at)->toBeNull();

    $this->gateway->onDetach = null;
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(hx_row('merchant_payment_methods', $this->card)->provider_detached_at)->not->toBeNull()
        ->and(array_column($this->gateway->detached, 2))->toBe(array_fill(0, 2, "merchant-payment-method:{$this->card}:detach"));
});

it('S5: a szolgáltató végleges elutasítását (pl. már leválasztott kártya) a söprögető nem ismétli örökké: egy riasztás, aztán kész', function () {
    Log::spy();
    $guest = (string) hx_row('merchant_payment_methods', $this->card)->customer_id;
    $this->gateway->onDetach = fn () => throw GatewayCallFailed::because('detach a saved card', GatewayFailure::RequestRejected);

    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'del-refused'])
        ->deleteJson("/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods/{$this->card}")->assertNoContent();

    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(hx_row('merchant_payment_methods', $this->card)->provider_detached_at)->not->toBeNull()
        ->and($this->gateway->detached)->toHaveCount(1);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'refused the detach'))->once();
});

it('S1: a visszatérítés ismétlését elutasító szolgáltató: egyszeri riasztás és emberre vár, nem 15 percenként', function () {
    Log::spy();
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::unanswered('refund a merchant payment');
    $refund = (string) mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->json('data.id');
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::because('refund a merchant payment', GatewayFailure::RequestRejected);

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    mr_as_tenant(fn () => app(MerchantRefunds::class)->sweep());
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    mr_as_tenant(fn () => app(MerchantRefunds::class)->sweep());

    expect(hx_row('merchant_refunds', $refund)->needs_attention_at)->not->toBeNull()
        ->and(hx_row('merchant_refunds', $refund)->status)->toBe('pending')
        ->and($this->gateway->merchantRefunds)->toHaveCount(2);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'a person decides'))->once();
});

it('S5: a ki sem ment leválasztás emberre vár egyszer — a söprögető nem bukik minden futáskor', function () {
    Log::spy();
    $guest = (string) hx_row('merchant_payment_methods', $this->card)->customer_id;
    $this->gateway->onDetach = fn () => throw new GatewayRequestNotSent('not sent');

    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'del-notsent'])
        ->deleteJson("/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods/{$this->card}")->assertNoContent();
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(hx_row('merchant_payment_methods', $this->card)->needs_attention_at)->not->toBeNull()
        ->and($this->gateway->detached)->toHaveCount(1);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'a person decides'))->once();
});

// ── Coverage of the remaining V4b paths: behaviour, not lines ────────────

it('B1: ugyanaz a hívó ugyanazzal a kulccsal MÁS kéréssel (a megjegyzett válasz után is) 422 idempotency-key-reused — terhelés és visszatérítés', function () {
    $payment = (string) hx_charge(key: 'same-key')->assertCreated()->json('data.id');
    hx_claims_expire();
    hx_charge(['amount' => ['amount_minor' => 31000, 'currency' => 'HUF']], key: 'same-key')
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');

    mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']], key: 'same-refund-key')->assertCreated();
    hx_claims_expire();
    mr_refund($payment, ['amount' => ['amount_minor' => 2000, 'currency' => 'HUF']], key: 'same-refund-key')
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');

    expect(hx_count('merchant_payments'))->toBe(1)
        ->and(hx_count('merchant_refunds'))->toBe(1);
});

it('a fizetni már nem tudó merchant mentett kártyáját sem terheljük: 409, írás nélkül', function () {
    mr_as_tenant(fn () => DB::table('merchants')->where('id', $this->merchant)->update(['charges_enabled' => false]));

    hx_charge()->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-cannot-charge');
    expect(hx_count('merchant_payments'))->toBe(0);
});

it('SCA az esemény útján: a visszakérdezett requires_action új hosztolt oldalt nyit; utána a lemondott szándék eseménye már nem kérdez', function () {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::Processing, reference: 'null_mpi_event_sca');
    $id = (string) hx_charge()->assertCreated()->assertJsonPath('data.status', 'processing')->json('data.id');
    $row = hx_row('merchant_payments', $id);
    $reads = 0;
    $this->gateway->onMerchantIntentRead = function (string $account, string $reference) use (&$reads) {
        $reads++;

        return new MerchantIntentReadback($reference, $account, false, MerchantIntentState::RequiresAction, hx_huf(30000), null, GatewayFailure::AuthenticationRequired);
    };
    $settle = fn () => mr_as_tenant(fn () => app(MerchantCharges::class)->settleIntent((string) $row->provider, (string) $row->account_reference, 'null_mpi_event_sca', false));

    expect($settle())->toBe(CheckoutSettlement::Settled)
        ->and(hx_row('merchant_payments', $id)->status)->toBe('requires_action')
        ->and(hx_row('merchant_payments', $id)->checkout_reference)->not->toBeNull()
        ->and($this->gateway->sequence)->toBe(['cancel-intent', 'checkout']);

    expect($settle())->toBe(CheckoutSettlement::Settled)
        ->and($reads)->toBe(1);

    // The daily reconciliation reads the recovery page, not the canceled intent.
    expect(mr_as_tenant(fn () => app(MerchantCharges::class)->reconcile(Carbon::now()->subDay())))->toMatchArray(['read' => 1, 'failed' => 0])
        ->and($reads)->toBe(1);
});

/** What a read-back does in the reconciliation tests: refused by the provider, or our own failure. */
function hx_failing(string $how, string $operation): Closure
{
    return fn () => throw ($how === 'refused'
        ? GatewayCallFailed::because($operation, GatewayFailure::RequestRejected)
        : new RuntimeException('the read-back could not be stored'));
}

it('az egyeztetés a szolgáltató végleges elutasítását vagy a saját hibáját hibának számolja, és megy tovább', function (string $how) {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => hx_answer($r, MerchantIntentState::Processing, reference: 'null_mpi_rc_'.substr($r->paymentId, 0, 8));
    hx_charge()->assertCreated();
    hx_charge()->assertCreated();
    $this->gateway->onMerchantIntentRead = hx_failing($how, 'read a merchant charge');
    Log::spy();

    expect(mr_as_tenant(fn () => app(MerchantCharges::class)->reconcile(Carbon::now()->subDay())))->toMatchArray(['read' => 2, 'failed' => 2]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $c) => $c['exception'] === ($how === 'refused' ? GatewayCallFailed::class : RuntimeException::class))->twice();
})->with(['refused', 'ours']);

it('a visszatérítés-egyeztetés a végleges elutasítást vagy a saját hibát hibának számolja, és megy tovább', function (string $how) {
    mr_charge($this->merchant, $this->card, 30000);
    mr_charge($this->merchant, $this->card, 20000);
    $this->gateway->onRefundList = hx_failing($how, 'list a merchant charge\'s refunds');
    Log::spy();

    expect(mr_as_tenant(fn () => app(MerchantRefunds::class)->reconcile(Carbon::now()->subDay())))->toMatchArray(['read' => 2, 'failed' => 2]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $m, array $c) => $c['exception'] === ($how === 'refused' ? GatewayCallFailed::class : RuntimeException::class))->twice();
})->with(['refused', 'ours']);

it('S2: a ki sem küldhető ISMÉTLÉS nem mond le a terhelésről — az első hívás elmehetett: emberre vár', function () {
    Log::spy();
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');
    $id = (string) hx_charge()->assertCreated()->json('data.id');
    $this->gateway->onMerchantCharge = fn () => throw new GatewayRequestNotSent('the replay could not be built');

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    hx_sweep();

    expect(hx_row('merchant_payments', $id)->status)->toBe('processing')
        ->and(hx_row('merchant_payments', $id)->needs_attention_at)->not->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'could not be sent; a person decides'))->once();
});

it('S2: a visszatérítés ki sem küldhető ismétlése sem mond le róla — emberre vár', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::unanswered('refund a merchant payment');
    $refund = (string) mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->json('data.id');
    $this->gateway->onMerchantRefund = fn () => throw new GatewayRequestNotSent('the replay could not be built');

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    mr_as_tenant(fn () => app(MerchantRefunds::class)->sweep());

    expect(hx_row('merchant_refunds', $refund)->status)->toBe('pending')
        ->and(hx_row('merchant_refunds', $refund)->needs_attention_at)->not->toBeNull();
});

it('a más fiókra, világra vagy összegre szóló visszatérítési válasz nem rögzül — pending marad, riasztással', function () {
    Log::spy();
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $this->gateway->onMerchantRefund = fn (MerchantRefundRequest $r) => new MerchantRefundReadback(
        'null_re_wrong_amount', $r->accountReference, false, null, hx_huf(999), MerchantRefundStatus::Succeeded,
    );

    $refund = (string) mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

    expect(hx_row('merchant_refunds', $refund)->provider_reference)->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'another account, world or amount'))->once();
});

it('a már törölt kártya újabb törlése új kulccsal 404; a szolgáltatói hiba (nem a szolgáltató szava) újrapróbálásra vár', function () {
    $guest = (string) hx_row('merchant_payment_methods', $this->card)->customer_id;
    $url = "/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods/{$this->card}";
    $this->gateway->onDetach = fn () => throw new RuntimeException('connection reset');

    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'del-1'])->deleteJson($url)->assertNoContent();
    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'del-2'])->deleteJson($url)->assertNotFound();

    expect(hx_row('merchant_payment_methods', $this->card)->provider_detached_at)->toBeNull();

    $this->gateway->onDetach = null;
    expect(mr_as_tenant(fn () => app(MerchantPaymentMethods::class)->sweep()))->toBe(['detached' => 1, 'attention' => 0, 'failed' => 0]);
});

it('ha a szolgáltató egy MÁSIK visszatérítésünk azonosítójával válaszol, az nem íródik rá — pending marad, riasztással', function () {
    Log::spy();
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $this->gateway->onMerchantRefund = fn (MerchantRefundRequest $r) => new MerchantRefundReadback(
        'null_re_same_answer', $r->accountReference, false, null, $r->amount, MerchantRefundStatus::Succeeded,
    );

    $first = (string) mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->json('data.id');
    $second = (string) mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

    expect(hx_row('merchant_refunds', $first)->provider_reference)->toBe('null_re_same_answer')
        ->and(hx_row('merchant_refunds', $second)->provider_reference)->toBeNull();
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'could not be recorded after the provider answered'))->once();
});

it('a másik világból visszaolvasott visszatérítés-lista semmit nem tükröz, és az egyeztetés hibának számolja', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $row = hx_row('merchant_payments', $payment);
    $this->gateway->onRefundList = fn (string $account, string $charge) => [
        new MerchantRefundReadback('null_re_live_world', $account, true, $charge, hx_huf(1000), MerchantRefundStatus::Succeeded),
    ];

    expect(mr_as_tenant(fn () => app(MerchantRefunds::class)->syncChargeRefunds((string) $row->provider, (string) $row->account_reference, (string) $row->charge_reference, false)))
        ->toBe(CheckoutSettlement::Mismatch)
        ->and(mr_as_tenant(fn () => app(MerchantRefunds::class)->reconcile(Carbon::now()->subDay())))->toMatchArray(['read' => 1, 'failed' => 1])
        ->and(hx_count('merchant_refunds'))->toBe(0);
});

// ── S10, S12 ─────────────────────────────────────────────────────────────

it('S10: a mentett kártyák listája lapozható; értelmezhetetlen cursor 422', function () {
    mr_saved_card($this->merchant, 'vemoa:guest_1');
    mr_saved_card($this->merchant, 'vemoa:guest_1');
    $guest = (string) hx_row('merchant_payment_methods', $this->card)->customer_id;
    $url = "/v1/merchants/{$this->merchant}/customers/{$guest}/payment-methods";

    $first = test()->withHeaders(mr_headers())->getJson("{$url}?limit=2")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.limit', 2);
    $cursor = (string) $first->json('meta.next_cursor');
    expect($cursor)->not->toBe('');

    $second = test()->withHeaders(mr_headers())->getJson("{$url}?limit=2&cursor=".urlencode($cursor))->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.next_cursor', null);
    expect(array_merge($first->json('data.*.id'), $second->json('data.*.id')))->toHaveCount(3)->each->toBeString();

    test()->withHeaders(mr_headers())->getJson("{$url}?cursor=garbage")->assertStatus(422);
});

it('S12: a payment_method uuid — más alak validációs hiba', function () {
    hx_charge(['payment_method' => 'pm_1Abc'])->assertStatus(422)->assertJsonValidationErrors(['payment_method']);
});

it('S12: egy fizetés visszatérítései listázhatók (a sikertelen is); idegen fizetés 404', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    mr_refund($payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']])->assertCreated();
    Carbon::setTestNow(Carbon::now()->addSecond());
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::because('refund a merchant payment', GatewayFailure::RequestRejected);
    mr_refund($payment, ['amount' => ['amount_minor' => 2000, 'currency' => 'HUF']])->assertStatus(409);

    test()->withHeaders(mr_headers())->getJson("/v1/merchant-payments/{$payment}/refunds")->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.status', 'succeeded')
        ->assertJsonPath('data.1.status', 'canceled');
    test()->withHeaders(mr_headers('other'))->getJson("/v1/merchant-payments/{$payment}/refunds")->assertNotFound();
});

// ── NIT: N1, provider overflow ───────────────────────────────────────────

it('N1: a Dashboardon adott visszatérítés nem olvad bele egy el sem küldött, nyitott sorunkba', function () {
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $row = hx_row('merchant_payments', $payment);
    mr_as_tenant(fn () => app(MerchantPayments::class)->openRefund($payment, hx_huf(5000)));
    mr_as_tenant(fn () => $this->inner->refundMerchantPayment(new MerchantRefundRequest(
        (string) $row->account_reference, (string) $row->intent_reference, (string) Str::uuid(), hx_huf(5000), false, null, 'dashboard-n1',
    )));

    mr_as_tenant(fn () => app(MerchantRefunds::class)->syncChargeRefunds((string) $row->provider, (string) $row->account_reference, (string) $row->charge_reference, false));

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->orderBy('origin')->get(['origin', 'status', 'provider_reference'])->all()))
        ->sequence(
            fn ($r) => $r->origin->toBe('api')->status->toBe('pending')->provider_reference->toBeNull(),
            fn ($r) => $r->origin->toBe('provider')->status->toBe('succeeded'),
        );
});

it('a plafont csak egy nyitott sorunk miatt túllépő Dashboard-visszatérítés: tény rögzítve auditba + riasztás, nem kivétel; a sor törlése után tükröződik', function () {
    Log::spy();
    $payment = mr_charge($this->merchant, $this->card, 30000);
    $row = hx_row('merchant_payments', $payment);
    $open = mr_as_tenant(fn () => app(MerchantPayments::class)->openRefund($payment, hx_huf(20000)));
    mr_as_tenant(fn () => $this->inner->refundMerchantPayment(new MerchantRefundRequest(
        (string) $row->account_reference, (string) $row->intent_reference, (string) Str::uuid(), hx_huf(15000), false, null, 'dashboard-over',
    )));
    $sync = fn () => mr_as_tenant(fn () => app(MerchantRefunds::class)->syncChargeRefunds((string) $row->provider, (string) $row->account_reference, (string) $row->charge_reference, false));

    $sync();

    expect(hx_count('merchant_refunds'))->toBe(1)
        ->and(mr_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_refund.provider_refund_unrecorded')->count()))->toBe(1)
        ->and(mr_as_tenant(fn () => (string) DB::table('audit_logs')->where('action', 'merchant_refund.provider_refund_unrecorded')->value('changes')))->not->toContain('provider_reference');
    Log::shouldHaveReceived('critical')->withArgs(fn (string $m) => str_contains($m, 'over the payment'))->once();

    mr_as_tenant(fn () => app(MerchantPayments::class)->moveRefundTo($open, MerchantRefundStatus::Canceled));
    $sync();

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->where('origin', 'provider')->value('amount_minor')))->toBe(15000);
});

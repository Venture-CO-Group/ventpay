<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V4b (ADR 0012 12., 4. kockázat): a söprögető (15 percenként) a
 * válasz nélkül maradt off-session terhelést és visszatérítést ugyanazzal a
 * kulccsal kérdezi újra; a napi egyeztetés a ventPay SAJÁT terheléseit olvassa
 * vissza a merchant fiókjáról — a feldolgozás alatti fizetést rendezi, a
 * Dashboardon adott visszatérítést tükrözi —, és soha nem importálja a
 * merchant ventPay-en kívüli fizetéseit: csak a tárolt terhelés-azonosítóinkat
 * kérdezi.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    Carbon::setTestNow(Carbon::parse('2026-12-12T12:00:00Z'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'sw-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', MR_SCOPES), 'customer_ref_prefix' => 'vemoa']);
    $this->context->forget();

    $this->inner = app(NullGateway::class);
    $this->gateway = new ScriptedGateway($this->inner);
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->card = mr_saved_card($this->merchant, 'vemoa:guest_1');
});

afterEach(fn () => Carbon::setTestNow());

function sw_charge(int $amount = 30000, string $key = ''): TestResponse
{
    return test()->withHeaders(mr_headers() + ['Idempotency-Key' => $key !== '' ? $key : 'c-'.Str::random(12)])
        ->postJson('/v1/merchant-payments', [
            'merchant' => test()->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => 'balance',
            'amount' => ['amount_minor' => $amount, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => test()->card,
            'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
        ]);
}

/** @return list<string> */
function sw_charge_keys(): array
{
    return array_values(array_filter(test()->gateway->connectKeys, fn (string $k) => str_starts_with($k, 'merchant-payment:')));
}

function sw_status(string $id): string
{
    return mr_as_tenant(fn () => (string) DB::table('merchant_payments')->where('id', $id)->value('status'));
}

it('a söprögető a válasz nélkül maradt terhelést ugyanazzal a kulccsal kérdezi újra', function () {
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');
    $id = (string) sw_charge()->assertCreated()->assertJsonPath('data.status', 'processing')->json('data.id');
    $this->gateway->onMerchantCharge = null;

    // Too young: the first answer may still be on its way.
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();
    expect(sw_status($id))->toBe('processing');

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(sw_status($id))->toBe('succeeded')
        ->and(sw_charge_keys())->toBe(["merchant-payment:{$id}:charge", "merchant-payment:{$id}:charge"]);
});

it('a söprögető a válasz nélkül maradt visszatérítést ugyanazzal a kulccsal kérdezi újra', function () {
    $payment = (string) sw_charge()->assertCreated()->json('data.id');
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::unanswered('refund a merchant payment');
    $refund = (string) mr_refund($payment)->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->gateway->onMerchantRefund = null;

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(array_map(fn (MerchantRefundRequest $r) => $r->idempotencyKey, $this->gateway->merchantRefunds))->toBe(["merchant-refund:{$refund}", "merchant-refund:{$refund}"])
        ->and(sw_status($payment))->toBe('refunded');
});

it('a kulcs emlékezetén túl a söprögető nem terhel újra: egyszer riaszt (a futás elbukik), utána emberre vár és nem bukik minden negyedórában (S6)', function () {
    $this->gateway->onMerchantCharge = fn () => throw GatewayCallFailed::unanswered('charge a saved card');
    $id = (string) sw_charge()->assertCreated()->json('data.id');
    $this->gateway->onMerchantCharge = null;

    Carbon::setTestNow(Carbon::now()->addHours(24));
    $this->artisan('ventpay:sweep-merchant-payments')->assertFailed();
    Carbon::setTestNow(Carbon::now()->addMinutes(15));
    $this->artisan('ventpay:sweep-merchant-payments')->assertSuccessful();

    expect(sw_status($id))->toBe('processing')
        ->and(mr_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->value('needs_attention_at')))->not->toBeNull()
        ->and(sw_charge_keys())->toHaveCount(1);
});

it('a napi egyeztetés rendezi a feldolgozás alatti terhelést a visszakérdezett állapot szerint', function () {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => new MerchantIntentReadback(
        reference: 'null_mpi_processing', accountReference: $r->accountReference, livemode: false,
        state: MerchantIntentState::Processing, amount: $r->amount, chargeReference: 'null_mch_processing', failure: null,
    );
    $id = (string) sw_charge()->assertCreated()->assertJsonPath('data.status', 'processing')->json('data.id');
    $this->gateway->onMerchantIntentRead = fn (string $account, string $ref) => new MerchantIntentReadback(
        reference: $ref, accountReference: $account, livemode: false,
        state: MerchantIntentState::Succeeded, amount: Money::of(30000, app(Currencies::class)->get('HUF')),
        chargeReference: 'null_mch_processing', failure: null,
    );

    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    expect(sw_status($id))->toBe('succeeded');
});

it('a napi egyeztetés tükrözi a Dashboardon adott visszatérítést a mi terhelésünkön — és csak a mi terheléseinket kérdezi', function () {
    $id = (string) sw_charge()->assertCreated()->json('data.id');
    $row = mr_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->first());

    // The merchant refunds on the provider's dashboard: no event reaches us.
    mr_as_tenant(fn () => $this->inner->refundMerchantPayment(new MerchantRefundRequest(
        accountReference: (string) $row->account_reference, intentReference: (string) $row->intent_reference,
        refundId: (string) Str::uuid(), amount: Money::of(5000, app(Currencies::class)->get('HUF')),
        refundPlatformFee: false, reason: null, idempotencyKey: 'dashboard-1',
    )));
    // The merchant's own sale, outside ventPay, on the same account.
    mr_as_tenant(fn () => $this->inner->chargeMerchantOffSession(new MerchantChargeRequest(
        accountReference: (string) $row->account_reference, paymentId: (string) Str::uuid(),
        amount: Money::of(9000, app(Currencies::class)->get('HUF')),
        platformFee: Money::of(0, app(Currencies::class)->get('HUF')),
        customerReference: 'null_cus_x', paymentMethodReference: 'null_pm_x', idempotencyKey: 'own-sale',
    )));

    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();
    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    $refunds = mr_as_tenant(fn () => DB::table('merchant_refunds')->get()->all());
    expect($refunds)->toHaveCount(1)
        ->and($refunds[0])->origin->toBe('provider')->amount_minor->toBe(5000)
        ->and(mr_as_tenant(fn () => DB::table('merchant_payments')->count()))->toBe(1)
        ->and(array_unique(array_column($this->gateway->refundLists, 1)))->toBe([(string) $row->charge_reference])
        ->and(sw_status($id))->toBe('partially_refunded');
});

it('a napi egyeztetés a beállított ablakon túli terhelést már nem kérdezi', function () {
    sw_charge()->assertCreated();

    Carbon::setTestNow(Carbon::now()->addDays(31));
    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    expect($this->gateway->refundLists)->toBe([]);
});

it('S11: az egyeztetés futásonkénti plafonnal, a legújabbtól olvas', function () {
    config()->set('ventpay.connect.reconcile_ceiling', 1);
    sw_charge()->assertCreated();
    Carbon::setTestNow(Carbon::now()->addMinute());
    $newest = (string) sw_charge()->assertCreated()->json('data.id');
    $charge = (string) mr_as_tenant(fn () => DB::table('merchant_payments')->where('id', $newest)->value('charge_reference'));

    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    expect(array_column($this->gateway->refundLists, 1))->toBe([$charge]);
});

it('S11: a szolgáltató korlátozása (429) halasztás — semmit nem jelöl hibásnak, a futás nem bukik', function () {
    sw_charge()->assertCreated();
    sw_charge()->assertCreated();
    $this->gateway->onRefundList = fn () => throw GatewayCallFailed::unanswered('list a merchant charge\'s refunds');

    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    expect($this->gateway->refundLists)->toHaveCount(1)
        ->and(mr_as_tenant(fn () => DB::table('merchant_payments')->whereNotNull('needs_attention_at')->count()))->toBe(0);
});

it('S11 (charge side): a terhelés-egyeztetés is plafonnal, a legújabbtól olvas', function () {
    config()->set('ventpay.connect.reconcile_ceiling', 1);
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => new MerchantIntentReadback('null_mpi_'.substr($r->paymentId, 0, 8), $r->accountReference, false, MerchantIntentState::Processing, $r->amount, null, null);
    sw_charge()->assertCreated()->assertJsonPath('data.status', 'processing');
    Carbon::setTestNow(Carbon::now()->addMinute());
    $newest = (string) sw_charge()->assertCreated()->json('data.id');
    $reads = [];
    $this->gateway->onMerchantIntentRead = function (string $account, string $reference) use (&$reads) {
        $reads[] = $reference;

        return $this->inner->retrieveMerchantIntent($account, $reference);
    };

    $this->artisan('ventpay:reconcile-merchant-payments');

    expect($reads)->toBe(['null_mpi_'.substr($newest, 0, 8)]);
});

it('S11 (charge side): a szolgáltató hallgatása (429) a terhelés-egyeztetést csendben megállítja', function () {
    $this->gateway->onMerchantCharge = fn (MerchantChargeRequest $r) => new MerchantIntentReadback('null_mpi_'.substr($r->paymentId, 0, 8), $r->accountReference, false, MerchantIntentState::Processing, $r->amount, null, null);
    sw_charge()->assertCreated();
    sw_charge()->assertCreated();
    $reads = 0;
    $this->gateway->onMerchantIntentRead = function () use (&$reads) {
        $reads++;

        throw GatewayCallFailed::unanswered('read a merchant charge');
    };

    $this->artisan('ventpay:reconcile-merchant-payments')->assertSuccessful();

    expect($reads)->toBe(1);
});

it('mindkettő ütemezve: a söprögető 15 percenként, az egyeztetés naponta', function () {
    $events = collect(app(Schedule::class)->events());
    $sweep = $events->first(fn ($e) => str_contains((string) $e->command, 'ventpay:sweep-merchant-payments'));
    $reconcile = $events->first(fn ($e) => str_contains((string) $e->command, 'ventpay:reconcile-merchant-payments'));

    expect($sweep?->expression)->toBe('*/15 * * * *')
        ->and($sweep->expiresAt)->toBe(60)
        ->and($reconcile)->not->toBeNull()
        ->and(explode(' ', (string) $reconcile->expression)[2])->toBe('*');
});

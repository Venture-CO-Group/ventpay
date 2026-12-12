<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutState;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * The Stripe side of Connect V4b's merchant money (StripeMerchantMoney),
 * against recorded shapes: what never leaves, what is the provider's word
 * and what is no answer at all — the distinction every caller's recovery
 * (park, cancel, replay) is built on.
 */

const SMM_ACCOUNT = 'acct_1MoneyAlpha00001';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.publishable_key', 'pk_'.'test_placeholder');

    $this->tenant = Tenant::create(['slug' => 'smm-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    smm_as_tenant(fn () => DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_platform', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Platform sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]));

    // Each test says what the provider answers; anything else is a stray call.
    $this->answer = fn (Request $r) => null;
    Http::fake(fn (Request $r) => ($this->answer)($r));
});

function smm_as_tenant(callable $run): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $run();
    } finally {
        $context->forget();
    }
}

/** Inside the bound tenant (smm_as_tenant). */
function smm_gateway(): ConnectGateway
{
    return app(GatewayFactory::class)->make('stripe');
}

/** @return array<string, mixed> */
function smm_fixture(string $name, array $overrides = []): array
{
    return array_replace(json_decode((string) file_get_contents(base_path("tests/Fixtures/stripe/connect/{$name}.json")), true, 512, JSON_THROW_ON_ERROR), $overrides);
}

function smm_huf(int $minor): Money
{
    return Money::of($minor, app(Currencies::class)->get('HUF'));
}

/** One adapter call, named so a dataset can carry it. */
function smm_call(string $call): mixed
{
    $g = smm_gateway();

    return match ($call) {
        'charge-bad-card' => $g->chargeMerchantOffSession(new MerchantChargeRequest(SMM_ACCOUNT, (string) Str::uuid(), smm_huf(30000), smm_huf(0), 'cus_Guest0001', 'not-a-card', 'k1')),
        'intent-bad' => $g->retrieveMerchantIntent(SMM_ACCOUNT, 'ch_notAnIntent'),
        'refund-bad-intent' => $g->refundMerchantPayment(new MerchantRefundRequest(SMM_ACCOUNT, 'ch_notAnIntent', (string) Str::uuid(), smm_huf(1000), false, null, 'k2')),
        'refund-read-bad' => $g->retrieveMerchantRefund(SMM_ACCOUNT, 'pi_notARefund'),
        'list-bad' => $g->listMerchantChargeRefunds(SMM_ACCOUNT, 're_notACharge'),
        'detach-bad' => $g->detachMerchantPaymentMethod(SMM_ACCOUNT, 'cus_notACard', 'k3'),
        'cancel-bad' => $g->cancelMerchantIntent(SMM_ACCOUNT, 're_notAnIntent', 'k4'),
        'cancel-bad-account' => $g->cancelMerchantIntent('cus_notAnAccount', 'pi_3Fine0001', 'k5'),
        'intent-gone' => $g->retrieveMerchantIntent(SMM_ACCOUNT, 'pi_3Gone0001'),
        'intent-other' => $g->retrieveMerchantIntent(SMM_ACCOUNT, 'pi_3Asked0001'),
        'refund-gone' => $g->retrieveMerchantRefund(SMM_ACCOUNT, 're_3Gone0001'),
        'refund-other' => $g->retrieveMerchantRefund(SMM_ACCOUNT, 're_3Asked0001'),
        'list' => $g->listMerchantChargeRefunds(SMM_ACCOUNT, 'ch_3OffSessionAlpha0001'),
        'list-other-charge' => $g->listMerchantChargeRefunds(SMM_ACCOUNT, 'ch_3Other0001'),
        'cancel' => $g->cancelMerchantIntent(SMM_ACCOUNT, 'pi_3OffSessionAlpha0001', 'k6'),
        'detach' => $g->detachMerchantPaymentMethod(SMM_ACCOUNT, 'pm_1GuestCard0001', 'k7'),
    };
}

it('a szolgáltató alakjának nem megfelelő azonosító ki sem megy — GatewayRequestNotSent, kérés nélkül', function (string $call) {
    expect(fn () => smm_as_tenant(fn () => smm_call($call)))->toThrow(GatewayRequestNotSent::class);

    Http::assertNothingSent();
})->with(['charge-bad-card', 'intent-bad', 'refund-bad-intent', 'refund-read-bad', 'list-bad', 'detach-bad', 'cancel-bad', 'cancel-bad-account']);

it('a visszakérdezés hibaválasza a szolgáltató szava; az olvashatatlan vagy másról szóló válasz „nincs válasz”', function (string $call, string $answer, GatewayFailure $expected) {
    $this->answer = fn () => match ($answer) {
        'missing' => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such object.']], 404),
        'intent' => Http::response(smm_fixture('payment_intent_succeeded')),
        'refund' => Http::response(smm_fixture('refund_succeeded')),
        'not-a-list' => Http::response(['object' => 'refund']),
        'bad-item' => Http::response(['object' => 'list', 'has_more' => false, 'data' => ['re_x']]),
        'list' => Http::response(['object' => 'list', 'has_more' => false, 'data' => [smm_fixture('refund_succeeded')]]),
    };

    try {
        smm_as_tenant(fn () => smm_call($call));
        $this->fail('The read should have failed.');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe($expected);
    }
})->with([
    'szándék: nem létezik' => ['intent-gone', 'missing', GatewayFailure::RequestRejected],
    'szándék: más szándékot ad vissza' => ['intent-other', 'intent', GatewayFailure::TemporarilyUnavailable],
    'visszatérítés: nem létezik' => ['refund-gone', 'missing', GatewayFailure::RequestRejected],
    'visszatérítés: más visszatérítést ad vissza' => ['refund-other', 'refund', GatewayFailure::TemporarilyUnavailable],
    'lista: hiba' => ['list', 'missing', GatewayFailure::RequestRejected],
    'lista: nem lista' => ['list', 'not-a-list', GatewayFailure::TemporarilyUnavailable],
    'lista: nem objektum elem' => ['list', 'bad-item', GatewayFailure::TemporarilyUnavailable],
    'lista: másik terhelés visszatérítése' => ['list-other-charge', 'list', GatewayFailure::TemporarilyUnavailable],
    'szándék lemondása: hiba' => ['cancel', 'missing', GatewayFailure::RequestRejected],
    'leválasztás: hiba' => ['detach', 'missing', GatewayFailure::RequestRejected],
]);

it('a félbehagyott lista nem teljes: tíz oldalon túl „nincs válasz”, nem egy csonka lista', function () {
    $pages = 0;
    $this->answer = function () use (&$pages) {
        $pages++;

        return Http::response(['object' => 'list', 'has_more' => true, 'data' => [smm_fixture('refund_succeeded', ['id' => 're_3Page'.$pages])]]);
    };

    expect(fn () => smm_as_tenant(fn () => smm_gateway()->listMerchantChargeRefunds(SMM_ACCOUNT, 'ch_3OffSessionAlpha0001')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
    expect($pages)->toBe(10);
});

it('a szándék és a visszatérítés állapota a ventPay saját állapotára képződik', function (string $stripe, MerchantIntentState $intent) {
    $this->answer = fn () => Http::response(smm_fixture('payment_intent_succeeded', ['status' => $stripe]));

    expect(smm_as_tenant(fn () => smm_gateway()->retrieveMerchantIntent(SMM_ACCOUNT, 'pi_3OffSessionAlpha0001'))->state)->toBe($intent);
})->with([
    'requires_action' => ['requires_action', MerchantIntentState::RequiresAction],
    'canceled' => ['canceled', MerchantIntentState::Canceled],
]);

it('a visszavont visszatérítés canceled', function () {
    $this->answer = fn () => Http::response(smm_fixture('refund_succeeded', ['status' => 'canceled']));

    expect(smm_as_tenant(fn () => smm_gateway()->retrieveMerchantRefund(SMM_ACCOUNT, 're_3OffSessionAlpha0001'))->status)->toBe(MerchantRefundStatus::Canceled);
});

it('a leválasztás és a lemondás a merchant fiókján, a kártya / a terhelés saját kulcsával megy', function () {
    $this->answer = fn (Request $r) => Http::response(str_ends_with($r->url(), '/detach')
        ? ['id' => 'pm_1GuestCard0001', 'object' => 'payment_method']
        : smm_fixture('payment_intent_processing', ['status' => 'canceled']));

    smm_as_tenant(function () {
        smm_gateway()->detachMerchantPaymentMethod(SMM_ACCOUNT, 'pm_1GuestCard0001', 'merchant-payment-method:x:detach');
        smm_gateway()->cancelMerchantIntent(SMM_ACCOUNT, 'pi_3OffSessionAlpha0001', 'merchant-payment:x:cancel-intent');
    });

    $tenant = $this->tenant->id;
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payment_methods/pm_1GuestCard0001/detach')
        && $r->header('Stripe-Account') === [SMM_ACCOUNT]
        && $r->header('Idempotency-Key') === ['ventpay_'.hash('sha256', "{$tenant}:merchant-card-detach:merchant-payment-method:x:detach")]);
    Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/payment_intents/pi_3OffSessionAlpha0001/cancel')
        && $r->header('Stripe-Account') === [SMM_ACCOUNT]);
});

it('V4c: a vita visszakérdezése a merchant fiókján megy; hibás hivatkozással el sem indul', function () {
    $this->answer = fn (Request $r) => str_contains($r->url(), '/v1/disputes/du_1DisputeAlpha0001')
        ? Http::response(smm_fixture('dispute_needs_response'))
        : null;

    $read = smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001'));

    expect($read->accountReference)->toBe(SMM_ACCOUNT)
        ->and($read->chargeReference)->toBe('ch_3OffSessionAlpha0001')
        ->and($read->amount->amountMinor)->toBe(30000)
        ->and($read->fundsWithdrawn)->toBeTrue()
        ->and(Http::recorded()[0][0]->header('Stripe-Account')[0] ?? null)->toBe(SMM_ACCOUNT)
        ->and(fn () => smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, '../accounts')))->toThrow(GatewayRequestNotSent::class);
});

it('V4c: ismeretlen vita-állapot, más objektum vagy hiányzó összeg nem válasz — a feldolgozó újrapróbál', function (array $overrides) {
    $this->answer = fn (Request $r) => Http::response(smm_fixture('dispute_needs_response', $overrides));

    $call = fn () => smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001'));

    expect($call)->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable));
})->with([
    'más vita' => [['id' => 'du_1DisputeOther0002']],
    'összeg nélkül' => [['amount' => null]],
]);

it('V4c: a szolgáltató elutasítása a vita olvasásakor az ő szava, nem „nincs válasz”', function () {
    $this->answer = fn (Request $r) => Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such dispute']], 404);

    expect(fn () => smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->not->toBe(GatewayFailure::TemporarilyUnavailable));
});

it('V4c: a Null driver terhelésén nincs vita, amit olvasni lehetne', function () {
    config()->set('ventpay.payments.driver', 'null');

    expect(fn () => smm_as_tenant(fn () => app(GatewayFactory::class)->make('null')->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001')))
        ->toThrow(GatewayCallFailed::class);
});

const SMM_SESSION = 'cs_test_LinkOpeningAlpha0001';

it('V4c: a lejáratás a merchant fiókján, a fizetés saját kulcsával megy; a sikeres válasz Expired', function () {
    $this->answer = fn (Request $r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/checkout/sessions/'.SMM_SESSION.'/expire')
        ? Http::response(smm_fixture('checkout_session_expired', ['id' => SMM_SESSION]))
        : null;

    $state = smm_as_tenant(fn () => smm_gateway()->expireMerchantCheckout(SMM_ACCOUNT, SMM_SESSION, 'merchant-payment:x:checkout-expire'));
    $sent = Http::recorded()[0][0];

    expect($state)->toBe(MerchantCheckoutState::Expired)
        ->and($sent->header('Stripe-Account')[0] ?? null)->toBe(SMM_ACCOUNT)
        // The payment's own key, scoped by the client as every write's is.
        ->and((string) ($sent->header('Idempotency-Key')[0] ?? ''))->toStartWith('ventpay_');
});

it('V4c: ha a lejáratást elutasítja, a visszakérdezett session állapota dönt — a már fizetett nem nyit újat', function () {
    $this->answer = fn (Request $r) => $r->method() === 'POST'
        ? Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'Only Checkout Sessions with a status in [open] can be expired.']], 400)
        : Http::response(smm_fixture('checkout_session_paid', ['id' => SMM_SESSION]));

    expect(smm_as_tenant(fn () => smm_gateway()->expireMerchantCheckout(SMM_ACCOUNT, SMM_SESSION, 'k')))->toBe(MerchantCheckoutState::Paid);
});

it('V4c: válasz nélküli lejáratás nem engedély — kivétel, nem állapot', function () {
    $this->answer = fn (Request $r) => Http::response('upstream', 503);

    expect(fn () => smm_as_tenant(fn () => smm_gateway()->expireMerchantCheckout(SMM_ACCOUNT, SMM_SESSION, 'k')))
        ->toThrow(GatewayCallFailed::class);
});

it('V4c: a ventPay oldalán elfogadott mandátumnál a Checkout a kártyát menti, a szöveget nem ismétli', function () {
    $this->answer = fn (Request $r) => Http::response(smm_fixture('checkout_session_created', [
        'id' => SMM_SESSION, 'url' => 'https://checkout.stripe.com/c/pay/'.SMM_SESSION,
    ]));

    $request = fn (?string $text, bool $consent) => new MerchantCheckoutRequest(
        accountReference: SMM_ACCOUNT, paymentId: (string) Str::uuid(), amount: smm_huf(12000), platformFee: smm_huf(0),
        description: 'Foglaló', successUrl: 'https://pay.test/m/pay/done', cancelUrl: 'https://pay.test/m/pay/canceled',
        saveCard: true, mandateText: $text, customerReference: null, idempotencyKey: 'merchant-payment:y:checkout:1',
        consentOnVentPayPage: $consent,
    );

    smm_as_tenant(fn () => smm_gateway()->createMerchantCheckout($request(null, true)));
    $body = Http::recorded()[0][0]->data();

    expect($body['payment_intent_data']['setup_future_usage'] ?? null)->toBe('off_session')
        ->and($body)->not->toHaveKey('custom_text')
        // Never both, and never neither.
        ->and(fn () => smm_as_tenant(fn () => smm_gateway()->createMerchantCheckout($request('szöveg', true))))->toThrow(InvalidArgumentException::class)
        ->and(fn () => smm_as_tenant(fn () => smm_gateway()->createMerchantCheckout($request(null, false))))->toThrow(InvalidArgumentException::class);
});

it('review B2: ismeretlen vita-állapot (prevented) a szolgáltató szava — nem „nincs válasz”, nem próbálkozik újra', function () {
    $this->answer = fn (Request $r) => Http::response(smm_fixture('dispute_needs_response', ['status' => 'prevented']));

    expect(fn () => smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001')))
        ->toThrow(fn (GatewayCallFailed $e) => expect($e->failure)->toBe(GatewayFailure::Unknown));
});

it('review B2: a warning_ állapot megkeresés, a többi chargeback', function (string $status, bool $inquiry) {
    $this->answer = fn (Request $r) => Http::response(smm_fixture('dispute_needs_response', ['status' => $status]));

    expect(smm_as_tenant(fn () => smm_gateway()->retrieveMerchantDispute(SMM_ACCOUNT, 'du_1DisputeAlpha0001'))->inquiry)->toBe($inquiry);
})->with([['warning_needs_response', true], ['warning_under_review', true], ['needs_response', false], ['lost', false]]);

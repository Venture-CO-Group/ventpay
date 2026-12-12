<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantRefundRequest;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V4b (ADR 0012 2., 12., 14. (a)): `POST /v1/merchant-payments/{id}/refunds`
 * — külön scope (`merchant_refunds.write`), a sor kulcsa a szolgáltatónál
 * (`merchant-refund:<id>`), a plafon a pénzmozgás előtt, és a nem válaszoló
 * szolgáltató nem vezet kettős visszatérítéshez. Limit és step-up a gépi úton
 * nincs (#133).
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'mr-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'mr-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    allow_return_origins($this->beta->id); // V5a

    $scopes = explode(' ', MR_SCOPES);
    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'payer', 'name' => 'Payer only', 'scopes' => ['merchant_payments.read', 'merchant_payments.write'], 'customer_ref_prefix' => 'payer']);
    $this->context->forget();

    $this->gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->card = mr_saved_card($this->merchant, 'vemoa:guest_1');
    $this->payment = mr_charge($this->merchant, $this->card, 30000);
});

it('részleges visszatérítés: 201, a sor kulcsa a szolgáltatónál, origin api, díj-rész 0, merchant_payment.refunded', function () {
    $response = mr_refund($this->payment, ['amount' => ['amount_minor' => 10000, 'currency' => 'HUF'], 'reason' => 'appointment_canceled_by_merchant'])
        ->assertCreated()
        ->assertJsonPath('data.merchant_payment_id', $this->payment)
        ->assertJsonPath('data.amount.amount_minor', 10000)
        ->assertJsonPath('data.platform_fee_refunded.amount_minor', 0)
        ->assertJsonPath('data.status', 'succeeded')
        ->assertJsonPath('data.origin', 'api')
        ->assertJsonPath('data.reason', 'appointment_canceled_by_merchant');

    $id = (string) $response->json('data.id');
    expect(end($this->gateway->connectKeys))->toBe("merchant-refund:{$id}")
        ->and($this->gateway->merchantRefunds[0]->refundPlatformFee)->toBeFalse()
        ->and(psp_leaks((string) $response->getContent()))->toBe([]);

    test()->withHeaders(mr_headers())->getJson("/v1/merchant-payments/{$this->payment}")
        ->assertJsonPath('data.status', 'partially_refunded')
        ->assertJsonPath('data.amount_refunded.amount_minor', 10000);

    $events = mr_as_tenant(fn () => DB::table('outbox_events')->where('name', 'merchant_payment.refunded')->get()->all());
    expect($events)->toHaveCount(1)
        ->and(json_decode((string) $events[0]->payload, true))->toMatchArray(['merchant_refund_id' => $id, 'origin' => 'api', 'refund_amount_minor' => 10000]);
});

it('összeg nélkül a teljes hátralévő összeg térül vissza', function () {
    mr_refund($this->payment, ['amount' => ['amount_minor' => 10000, 'currency' => 'HUF']])->assertCreated();

    mr_refund($this->payment)->assertCreated()->assertJsonPath('data.amount.amount_minor', 20000);

    test()->withHeaders(mr_headers())->getJson("/v1/merchant-payments/{$this->payment}")->assertJsonPath('data.status', 'refunded');
});

it('merchant_refunds.write nélkül 403 — a fizetés indítása nem jogosít visszatérítésre', function () {
    mr_refund($this->payment, client: 'payer', scope: 'merchant_payments.read merchant_payments.write')->assertStatus(403);
    expect(mr_counts()['refunds'])->toBe(0);
});

it('más app vagy más bérlő fizetése, vagy nem létező: ugyanaz a 404, és semmi nem íródik', function () {
    $others = mr_merchant('other:salon_1', 'other');
    $othersPayment = mr_charge($others, mr_saved_card($others, 'other:guest_1'), 5000, 'other', 'other:guest_1');
    $before = mr_counts();

    foreach ([$othersPayment, (string) Str::uuid(), 'not-a-uuid'] as $payment) {
        mr_refund($payment)->assertStatus(404)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-payment-not-found');
    }

    test()->withHeaders(mr_headers(tenant: $this->beta->id) + ['Idempotency-Key' => 'beta'])
        ->postJson("/v1/merchant-payments/{$this->payment}/refunds", [])->assertStatus(404);

    expect(mr_counts())->toBe($before);
});

it('a fizetésnél többet nem lehet visszatéríteni: 422 refund-exceeds-payment, a pénzmozgás előtt', function () {
    $before = mr_counts();

    mr_refund($this->payment, ['amount' => ['amount_minor' => 30001, 'currency' => 'HUF']])->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/refund-exceeds-payment');

    expect(mr_counts())->toBe($before)
        ->and($this->gateway->merchantRefunds)->toBe([]);
});

it('más pénznemű összeg 422, és semmi nem íródik', function () {
    $before = mr_counts();

    mr_refund($this->payment, ['amount' => ['amount_minor' => 100, 'currency' => 'EUR']])->assertStatus(422);

    expect(mr_counts())->toBe($before);
});

it('érvénytelen ok 422', function () {
    mr_refund($this->payment, ['reason' => 'because'])->assertStatus(422)->assertJsonValidationErrors(['reason']);
});

it('pénz nélküli fizetésre 409 merchant-payment-not-refundable', function () {
    $open = (string) test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'open'])->postJson('/v1/merchant-payments', [
        'merchant' => $this->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => 'deposit',
        'amount' => ['amount_minor' => 5000, 'currency' => 'HUF'],
        'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
    ])->assertCreated()->json('data.id');

    mr_refund($open)->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-payment-not-refundable');
});

it('ugyanazzal az Idempotency-Key-jel a megismételt kérés ugyanazt a visszatérítést adja, egyetlen szolgáltatói hívással', function () {
    $first = mr_refund($this->payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']], key: 'same')->assertCreated();
    $second = mr_refund($this->payment, ['amount' => ['amount_minor' => 1000, 'currency' => 'HUF']], key: 'same')->assertCreated();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($this->gateway->merchantRefunds)->toHaveCount(1)
        ->and(mr_counts()['refunds'])->toBe(1);
});

it('a szolgáltató elutasítja: 409 merchant-refund-refused, a sor canceled, a fizetés összegei érintetlenek', function () {
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::because('refund a merchant payment', GatewayFailure::RequestRejected);

    mr_refund($this->payment)->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-refund-refused');

    expect(mr_as_tenant(fn () => DB::table('merchant_refunds')->pluck('status')->all()))->toBe(['canceled'])
        ->and(mr_counts()['refunded'])->toBe(0);
    test()->withHeaders(mr_headers())->getJson("/v1/merchant-payments/{$this->payment}")->assertJsonPath('data.status', 'succeeded');
});

it('nincs válasz: 201 pending; a söprögető ugyanazzal a kulccsal hívja újra, és rendezi', function () {
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::unanswered('refund a merchant payment');

    $id = mr_refund($this->payment, key: 'doubt')->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
    mr_refund($this->payment, key: 'doubt')->assertCreated()->assertJsonPath('data.id', $id);

    $this->gateway->onMerchantRefund = null;
    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    $counts = mr_as_tenant(fn () => app(MerchantRefunds::class)->sweep());
    Carbon::setTestNow();

    expect($counts['replayed'])->toBe(1)
        ->and(array_map(fn (MerchantRefundRequest $r) => $r->idempotencyKey, $this->gateway->merchantRefunds))->toBe(["merchant-refund:{$id}", "merchant-refund:{$id}"])
        ->and(mr_as_tenant(fn () => DB::table('merchant_refunds')->where('id', $id)->first()))
        ->status->toBe('succeeded')
        ->provider_reference->not->toBeNull();
});

it('a söprögető a kulcs emlékezetén túl a szolgáltató teljes listájából dönt: amit nem ismer, az canceled', function () {
    $this->gateway->onMerchantRefund = fn () => throw GatewayCallFailed::unanswered('refund a merchant payment');
    $id = mr_refund($this->payment)->assertCreated()->json('data.id');
    $this->gateway->onMerchantRefund = null;

    Carbon::setTestNow(Carbon::now()->addHours(24));
    $counts = mr_as_tenant(fn () => app(MerchantRefunds::class)->sweep());
    Carbon::setTestNow();

    expect($counts['canceled'])->toBe(1)
        ->and($this->gateway->merchantRefunds)->toHaveCount(1)
        ->and(mr_as_tenant(fn () => DB::table('merchant_refunds')->where('id', $id)->value('status')))->toBe('canceled')
        ->and(mr_counts()['refunded'])->toBe(0);
});

it('éles világban a Connect kapcsolója nélkül 409 connect-not-live, és semmi nem íródik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', false);
    mr_as_tenant(fn () => DB::table('merchant_payments')->where('id', $this->payment)->update(['status' => 'succeeded']));
    $before = mr_counts();

    $refund = fn () => mr_as_tenant(function () {
        app(TenantContext::class)->bind(test()->tenant->id, Mode::Live);

        return app(MerchantRefunds::class)->refund(test()->payment, null, null);
    });

    expect($refund)->toThrow(ConnectNotLive::class)
        ->and(mr_counts())->toBe($before);
});

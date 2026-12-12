<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutSession;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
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

uses(RefreshesSchema::class);

/*
 * Connect V4a (ADR 0012 2., 7.): `/v1/merchant-payments` — a vendég a merchant
 * fiókjára fizet a szolgáltató hosztolt oldalán. A Null driverrel, nulla
 * hitelesítővel: a fizetés rögzül, a válasz a ventPay saját `/r/{token}`
 * linkjét adja, és szolgáltató neve vagy azonosítója sehol.
 */

const MP_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'mp-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'mp-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $scopes = explode(' ', MP_SCOPES);
    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'mreader', 'name' => 'Merchants only', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'mreader']);
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => $scopes, 'customer_ref_prefix' => 'vlive', 'livemode' => true]);
    $this->context->forget();

    // V5a: the return origins the tests' success_url/cancel_url use.
    allow_return_origins($this->tenant->id);
    allow_return_origins($this->beta->id);

    $this->merchant = mp_merchant($this->tenant->id);
});

function mp_headers(string $tenantId, string $client = 'vemoa', string $scope = MP_SCOPES): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ])), 'Accept' => 'application/json'];
}

function mp_merchant(string $tenantId, string $ref = 'vemoa:salon_1', string $client = 'vemoa', bool $canCharge = true): string
{
    $id = (string) test()->withHeaders(mp_headers($tenantId, $client) + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson('/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    if ($canCharge) {
        $context = app(TenantContext::class);
        $context->bind($tenantId, Mode::Test);
        DB::table('merchants')->where('id', $id)->update(['status' => 'active', 'charges_enabled' => true]);
        $context->forget();
    }

    return $id;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mp_body(string $merchant, array $overrides = []): array
{
    return $overrides + [
        'merchant' => $merchant,
        'customer_ref' => 'vemoa:guest_1',
        'amount' => ['amount_minor' => 12000, 'currency' => 'HUF'],
        'purpose' => 'deposit',
        'success_url' => 'https://vemoa.test/booking/1/paid',
        'cancel_url' => 'https://vemoa.test/booking/1',
        'metadata' => ['external_ref' => 'booking_1'],
    ];
}

function mp_post(string $tenantId, array $body, string $client = 'vemoa', ?string $key = null)
{
    return test()->withHeaders(mp_headers($tenantId, $client) + ['Idempotency-Key' => $key ?? 'mp-'.Str::random(12)])
        ->postJson('/v1/merchant-payments', $body);
}

function mp_as_tenant(callable $read): mixed
{
    $context = app(TenantContext::class);
    $context->bind(test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

it('rögzíti a fizetést, és a ventPay saját /r/ linkjét adja — szolgáltató nélkül a válaszban, díj nélkül', function () {
    $response = mp_post($this->tenant->id, mp_body($this->merchant))->assertCreated()
        ->assertJsonPath('data.merchant_id', $this->merchant)
        ->assertJsonPath('data.status', 'requires_payment_method')
        ->assertJsonPath('data.purpose', 'deposit')
        ->assertJsonPath('data.amount.amount_minor', 12000)
        ->assertJsonPath('data.platform_fee.amount_minor', 0)
        ->assertJsonPath('data.off_session', false)
        ->assertJsonPath('data.payment_method', null)
        ->assertJsonPath('data.external_ref', 'booking_1')
        ->assertJsonPath('data.next_action.type', 'redirect')
        ->assertJsonPath('data.next_action.action_url', null);

    expect((string) $response->json('data.next_action.redirect_url'))->toStartWith(rtrim((string) config('app.url'), '/').'/r/')
        ->and(psp_leaks((string) $response->getContent()))->toBe([]);

    $row = mp_as_tenant(fn () => DB::table('merchant_payments')->where('id', $response->json('data.id'))->first());
    expect($row->provider)->toBe('null')
        ->and($row->checkout_reference)->toStartWith('null_mcs_')
        ->and($row->platform_fee_minor)->toBe(0)
        ->and($row->save_for)->toBeNull()
        ->and(DB::table('gateway_object_owners')->where('object_reference', $row->checkout_reference)->value('object_kind'))->toBe('checkout_session');

    // The redirect leads to the hosted page, and nowhere else.
    $token = substr((string) $response->json('data.next_action.redirect_url'), strrpos((string) $response->json('data.next_action.redirect_url'), '/') + 1);
    $this->get('/r/'.$token)->assertStatus(302)->assertHeader('Location', 'https://checkout.null.invalid/'.$row->checkout_reference);
});

it('a kimenő Checkout-kulcs a rekord azonosítójából jön; ugyanazzal az Idempotency-Key-jel a második hívás ugyanazt adja, új fizetés nélkül', function () {
    $first = mp_post($this->tenant->id, mp_body($this->merchant), key: 'same-key')->assertCreated();
    $second = mp_post($this->tenant->id, mp_body($this->merchant), key: 'same-key')->assertCreated();

    expect($second->json('data.id'))->toBe($first->json('data.id'))
        ->and($second->json('data.next_action.redirect_url'))->toBe($first->json('data.next_action.redirect_url'))
        ->and(mp_as_tenant(fn () => DB::table('merchant_payments')->count()))->toBe(1);
});

it('kártyamentés mandátum nélkül 422; a mandátummal a ajánlat a fizetésen ül, mandátum-sor még nincs', function () {
    mp_post($this->tenant->id, mp_body($this->merchant, ['save_payment_method_for' => 'off_session']))->assertStatus(422)
        ->assertJsonValidationErrors(['mandate']);

    $response = mp_post($this->tenant->id, mp_body($this->merchant, [
        'save_payment_method_for' => 'off_session',
        'mandate' => [
            'text_version' => 'salon-2026-12',
            'text' => 'A szalon a foglalás maradékát és a lemondási díjat erről a kártyáról terhelheti.',
            'purposes' => ['balance', 'pass'],
            'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'],
        ],
    ]))->assertCreated();

    $row = mp_as_tenant(fn () => DB::table('merchant_payments')->where('id', $response->json('data.id'))->first());
    expect($row->save_for)->toBe('off_session')
        ->and($row->mandate_text_version)->toBe('salon-2026-12')
        ->and(json_decode((string) $row->mandate_purposes, true))->toBe(['balance', 'pass'])
        ->and($row->mandate_max_amount_minor)->toBe(50000)
        // #161: without a daily limit in the offer, the default — one a day.
        ->and($row->mandate_max_charges_per_day)->toBe(1)
        ->and(mp_as_tenant(fn () => DB::table('merchant_mandates')->count()))->toBe(0);
});

it('#161: a mandátum-ajánlat napi terhelés-korlátja 1–10 között adható meg, és a fizetésen ül; ezen kívül 422', function () {
    $offer = fn (mixed $perDay): array => mp_body($this->merchant, [
        'save_payment_method_for' => 'off_session',
        'mandate' => [
            'text_version' => 'salon-2026-12',
            'text' => 'A szalon a foglalás maradékát erről a kártyáról terhelheti.',
            'purposes' => ['balance'],
            'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'],
            'max_charges_per_day' => $perDay,
        ],
    ]);

    foreach ([0, 11, 'két', 1.5] as $wrong) {
        mp_post($this->tenant->id, $offer($wrong))->assertStatus(422)->assertJsonValidationErrors(['mandate.max_charges_per_day']);
    }

    $id = mp_post($this->tenant->id, $offer(3))->assertCreated()->json('data.id');

    expect(mp_as_tenant(fn () => DB::table('merchant_payments')->where('id', $id)->value('mandate_max_charges_per_day')))->toBe(3);
});

it('a mandátum szövege és az external_ref nem hordozhat e-mail-címet; a szöveg legfeljebb 1200 karakter; a plafon a fizetés pénznemében', function () {
    $mandate = fn (array $o = []) => $o + [
        'text_version' => 'v1', 'text' => 'Terhelhető.', 'purposes' => ['balance'],
        'max_amount' => ['amount_minor' => 50000, 'currency' => 'HUF'],
    ];

    mp_post($this->tenant->id, mp_body($this->merchant, ['save_payment_method_for' => 'off_session', 'mandate' => $mandate(['text' => 'Kiss Anna (anna@example.test) hozzájárul.'])]))
        ->assertStatus(422)->assertJsonValidationErrors(['mandate.text']);
    mp_post($this->tenant->id, mp_body($this->merchant, ['save_payment_method_for' => 'off_session', 'mandate' => $mandate(['text' => str_repeat('a', 1201)])]))
        ->assertStatus(422)->assertJsonValidationErrors(['mandate.text']);
    mp_post($this->tenant->id, mp_body($this->merchant, ['save_payment_method_for' => 'off_session', 'mandate' => $mandate(['max_amount' => ['amount_minor' => 100, 'currency' => 'EUR']])]))
        ->assertStatus(422)->assertJsonValidationErrors(['mandate.max_amount.currency']);
    mp_post($this->tenant->id, mp_body($this->merchant, ['metadata' => ['external_ref' => 'guest anna@example.test']]))
        ->assertStatus(422)->assertJsonValidationErrors(['metadata.external_ref']);

    expect(mp_as_tenant(fn () => DB::table('merchant_payments')->count()))->toBe(0);
});

it('V4b: off_session mentett kártya nélkül, vagy mentett kártya off_session nélkül 422 (a teljes út: MerchantOffSessionApiTest)', function () {
    mp_post($this->tenant->id, mp_body($this->merchant, ['off_session' => true]))->assertStatus(422)->assertJsonValidationErrors(['payment_method']);
    mp_post($this->tenant->id, mp_body($this->merchant, ['payment_method' => (string) Str::uuid()]))->assertStatus(422)->assertJsonValidationErrors(['payment_method']);
});

it('a platformdíj kérésben nem adható meg: a mező figyelmen kívül marad, a díj 0', function () {
    mp_post($this->tenant->id, mp_body($this->merchant, ['platform_fee' => ['amount_minor' => 500, 'currency' => 'HUF']]))->assertCreated()
        ->assertJsonPath('data.platform_fee.amount_minor', 0);
});

it('fizetni még nem tudó merchantra 409 merchant-cannot-charge, és semmi nem íródik', function () {
    $pending = mp_merchant($this->tenant->id, 'vemoa:salon_2', canCharge: false);
    $audits = mp_as_tenant(fn () => DB::table('audit_logs')->count());

    mp_post($this->tenant->id, mp_body($pending))->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/merchant-cannot-charge');

    expect(mp_as_tenant(fn () => [DB::table('merchant_payments')->count(), DB::table('customers')->count(), DB::table('audit_logs')->count()]))
        ->toBe([0, 0, $audits]);
});

it('idegen bérlő, más app előtagja vagy nem létező merchant: ugyanaz a 404', function () {
    $foreign = mp_merchant($this->beta->id, 'vemoa:salon_9');
    $others = mp_merchant($this->tenant->id, 'other:salon_1', 'other');

    foreach ([$foreign, $others, (string) Str::uuid()] as $merchant) {
        mp_post($this->tenant->id, mp_body($merchant))->assertStatus(404)
            ->assertJsonPath('type', 'https://ventpay.app/problems/merchant-not-found');
    }
});

it('más app vendég-hivatkozásával nem lehet fizetést indítani', function () {
    mp_post($this->tenant->id, mp_body($this->merchant, ['customer_ref' => 'other:guest_1']))->assertStatus(422);
    expect(mp_as_tenant(fn () => DB::table('merchant_payments')->count()))->toBe(0);
});

it('merchant_payments.write nélkül 403', function () {
    test()->withHeaders(mp_headers($this->tenant->id, 'mreader', 'merchants.read merchants.write') + ['Idempotency-Key' => 'noscope'])
        ->postJson('/v1/merchant-payments', mp_body($this->merchant))->assertStatus(403);
});

it('lekérés és lista: előtag-szűrt, meta.next_cursor, rossz cursor 422; idegen fizetés 404', function () {
    $ids = [];
    foreach (range(1, 3) as $i) {
        $ids[] = mp_post($this->tenant->id, mp_body($this->merchant, ['metadata' => ['external_ref' => "booking_{$i}"]]))->assertCreated()->json('data.id');
    }
    $othersMerchant = mp_merchant($this->tenant->id, 'other:salon_1', 'other');
    $othersPayment = mp_post($this->tenant->id, mp_body($othersMerchant, ['customer_ref' => 'other:guest_1']), 'other')->assertCreated()->json('data.id');

    $show = test()->withHeaders(mp_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$ids[0]}")->assertOk()
        ->assertJsonPath('data.id', $ids[0])
        ->assertJsonPath('data.next_action', null);
    expect(psp_leaks((string) $show->getContent()))->toBe([]);

    test()->withHeaders(mp_headers($this->tenant->id))->getJson("/v1/merchant-payments/{$othersPayment}")->assertStatus(404);
    test()->withHeaders(mp_headers($this->beta->id))->getJson("/v1/merchant-payments/{$ids[0]}")->assertStatus(404);

    // Oldest first by (created_at, id): the whole list once, then in pages.
    $all = array_column(test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments')->assertOk()->json('data'), 'id');
    expect($all)->toEqualCanonicalizing($ids);

    $page = test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?limit=2')->assertOk();
    expect(array_column($page->json('data'), 'id'))->toBe(array_slice($all, 0, 2))
        ->and($page->json('meta.next_cursor'))->not->toBeNull();

    $rest = test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?limit=2&cursor='.urlencode((string) $page->json('meta.next_cursor')))->assertOk();
    expect(array_column($rest->json('data'), 'id'))->toBe([$all[2]])
        ->and($rest->json('meta.next_cursor'))->toBeNull();

    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?cursor=garbage')->assertStatus(422);

    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?external_ref=booking_2')->assertOk()
        ->assertJsonPath('data.0.id', $ids[1])->assertJsonCount(1, 'data');
    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?customer_ref=vemoa:guest_1&merchant='.$this->merchant)->assertOk()
        ->assertJsonCount(3, 'data');
    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?customer_ref=vemoa:nobody')->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');
});

it('éles merchantra a kapcsoló kikapcsolása után a fizetésindítás 409 connect-not-live, és semmi nem íródik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $live = (string) test()->withHeaders(mp_headers($this->tenant->id, 'vemoa-live') + ['Idempotency-Key' => 'live-m'])
        ->postJson('/v1/merchants', [
            'external_ref' => 'vlive:salon_1', 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    config()->set('ventpay.live.connect', false);
    allow_return_origins($this->tenant->id, mode: Mode::Live);
    $this->context->bind($this->tenant->id, Mode::Live);
    $audits = DB::table('audit_logs')->count();
    $this->context->forget();

    mp_post($this->tenant->id, mp_body($live, ['customer_ref' => 'vlive:guest_1']), 'vemoa-live')->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');

    $this->context->bind($this->tenant->id, Mode::Live);
    expect([DB::table('merchant_payments')->count(), DB::table('customers')->where('external_ref', 'vlive:guest_1')->count(), DB::table('audit_logs')->count()])
        ->toBe([0, 0, $audits]);
    $this->context->forget();
});

it('a szolgáltatói kulcs merchant-payment:<id>:checkout:1 — a rekordból, nem a hívóéból', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    $id = mp_post($this->tenant->id, mp_body($this->merchant), key: 'caller-key-1')->assertCreated()->json('data.id');

    expect($gateway->connectKeys)->toBe(["merchant-payment:{$id}:checkout:1"]);
});

it('ha a szolgáltató nem nyit Checkoutot, a fizetés canceled lesz, link nincs, és az új kulcsú újrapróbálás új fizetés', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $gateway->failMerchantCheckout = true;

    mp_post($this->tenant->id, mp_body($this->merchant), key: 'fail-1')->assertStatus(500);

    expect(mp_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))->toBe(['canceled'])
        ->and(DB::table('payment_action_links')->count())->toBe(0);

    $gateway->failMerchantCheckout = false;
    mp_post($this->tenant->id, mp_body($this->merchant), key: 'fail-2')->assertCreated()
        ->assertJsonPath('data.status', 'requires_payment_method');
});

it('S6: a lista idegen előtagú customer_ref-re 422 unknown-reference, mint a létrehozás', function () {
    mp_post($this->tenant->id, mp_body($this->merchant))->assertCreated();
    $othersMerchant = mp_merchant($this->tenant->id, 'other:salon_1', 'other');
    mp_post($this->tenant->id, mp_body($othersMerchant, ['customer_ref' => 'other:guest_1']), 'other')->assertCreated();

    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?customer_ref=other:guest_1')
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');
    test()->withHeaders(mp_headers($this->tenant->id))->getJson('/v1/merchant-payments?customer_ref=other:nobody')
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');
});

it('S5: ha a hivatkozás rögzítése bukik a sikeres szolgáltatói hívás után, a fizetés canceled lesz', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $gateway->onMerchantCheckout = fn () => new MerchantCheckoutSession('null_mcs_the_same_one', 'https://checkout.null.invalid/x', Carbon::now()->addDay());

    mp_post($this->tenant->id, mp_body($this->merchant), key: 'first-ref')->assertCreated();
    mp_post($this->tenant->id, mp_body($this->merchant), key: 'second-ref')->assertStatus(500);

    // The clock is frozen: both rows share created_at, so the order is not asserted.
    expect(mp_as_tenant(fn () => DB::table('merchant_payments')->pluck('status')->all()))
        ->toEqualCanonicalizing(['requires_payment_method', 'canceled'])
        ->and(DB::table('payment_action_links')->count())->toBe(1);
});

it('S5: ha a canceled-re állítás is bukik, az EREDETI hiba megy tovább, és mindkettő a naplóba kerül', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);
    $gateway->onMerchantCheckout = function (MerchantCheckoutRequest $request) {
        // The payment moved on meanwhile: canceling it is a forbidden transition.
        DB::table('merchant_payments')->where('id', $request->paymentId)->update(['status' => 'failed', 'failure_code' => 'other']);

        throw GatewayCallFailed::because('open a merchant checkout', GatewayFailure::TemporarilyUnavailable);
    };
    Log::spy();

    $start = fn () => mp_as_tenant(fn () => app(MerchantCheckouts::class)->start(new MerchantCheckoutStart(
        merchantId: $this->merchant, customerId: app(Customers::class)->create('vemoa:guest_x', null, 'vemoa:guest_x')->id,
        purpose: MerchantPaymentPurpose::Deposit, amount: Money::of(12000, app(Currencies::class)->get('HUF')),
        description: 'x', successUrl: 'https://vemoa.test/ok', cancelUrl: 'https://vemoa.test/no', externalRef: null, mandateOffer: null,
    )));

    expect($start)->toThrow(GatewayCallFailed::class);
    Log::shouldHaveReceived('critical')->withArgs(fn (string $message) => str_contains($message, 'could not be canceled'))->once();
});

it('V5a: a success_url és a cancel_url originje a bérlő engedélylistáján kell legyen — különben 422, és semmi nem íródik', function (array $urls, string $field) {
    $audits = mp_as_tenant(fn () => DB::table('audit_logs')->count());

    mp_post($this->tenant->id, mp_body($this->merchant, $urls))->assertStatus(422)->assertJsonValidationErrors([$field]);

    expect(mp_as_tenant(fn () => [DB::table('merchant_payments')->count(), DB::table('customers')->count(), DB::table('audit_logs')->count()]))
        ->toBe([0, 0, $audits]);
})->with([
    'idegen origin' => [['success_url' => 'https://evil.test/paid'], 'success_url'],
    'aldomain' => [['cancel_url' => 'https://book.vemoa.test/back'], 'cancel_url'],
    'más port' => [['success_url' => 'https://vemoa.test:8443/paid'], 'success_url'],
    'user info' => [['success_url' => 'https://vemoa.test@evil.test/paid'], 'success_url'],
    'backslash' => [['cancel_url' => 'https://evil.test\\@vemoa.test/x'], 'cancel_url'],
]);

it('V5a: üres engedélylistájú bérlő minden visszatérési címét elutasítja (nincs „bármely https” tartalék)', function () {
    $gamma = Tenant::create(['slug' => 'mp-gamma', 'name' => 'Gamma', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($gamma->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => explode(' ', MP_SCOPES), 'customer_ref_prefix' => 'vemoa']);
    $this->context->forget();
    $merchant = mp_merchant($gamma->id);

    mp_post($gamma->id, mp_body($merchant))->assertStatus(422)->assertJsonValidationErrors(['success_url', 'cancel_url']);

    allow_return_origins($gamma->id);
    mp_post($gamma->id, mp_body($merchant))->assertCreated();
});

it('V5a: a tesztvilág listája az élő világban nem érvényes', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $live = (string) test()->withHeaders(mp_headers($this->tenant->id, 'vemoa-live') + ['Idempotency-Key' => 'live-rm'])
        ->postJson('/v1/merchants', [
            'external_ref' => 'vlive:salon_1', 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    mp_post($this->tenant->id, mp_body($live, ['customer_ref' => 'vlive:guest_1']), 'vemoa-live')->assertStatus(422)
        ->assertJsonValidationErrors(['success_url', 'cancel_url']);
});

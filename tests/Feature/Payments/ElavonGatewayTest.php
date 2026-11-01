<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Infrastructure\Elavon\ElavonAmounts;
use App\Modules\Payments\Infrastructure\Elavon\ElavonCredentials;
use App\Modules\Payments\Infrastructure\Elavon\ElavonGateway;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A harmadik gateway: Elavon (tulajdonosi döntés, 2026-11-01). Minden hívás
 * hamis HTTP-n megy — sandbox-hozzáférés még nincs; amit a sandboxnak kell
 * megerősítenie, az a HUMAN-QUEUE #142-ben áll.
 */
const ELAVON_BASE = 'https://api.sandbox.elavonpayments.com';

function elavon_gateway(): ElavonGateway
{
    /** @var ElavonGateway */
    return app(GatewayFactory::class)->make('elavon');
}

function elavon_money(int $minor, string $currency = 'HUF'): Money
{
    return Money::of($minor, app(Currencies::class)->get($currency));
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function elavon_sale(array $overrides = []): array
{
    return $overrides + [
        'href' => ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc',
        'id' => 'sale0001aaaabbbbcccc',
        'type' => 'sale',
        'state' => 'captured',
        'isAuthorized' => true,
        'total' => ['amount' => '31000', 'currencyCode' => 'HUF'],
        'createdAt' => '2026-11-01T10:00:00.000Z',
        'modifiedAt' => '2026-11-01T10:00:01.000Z',
        'failures' => [],
    ];
}

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_testing_000');
    config()->set('ventpay.payments.elavon.sandbox_base_url', ELAVON_BASE);

    $this->tenant = Tenant::create(['slug' => 'elavon-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'elavon',
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

it('a pénzt az Elavon tizedes szövegévé alakítja, devizánként, és vissza — lebegőpontos szám nélkül', function () {
    $amounts = new ElavonAmounts;

    expect($amounts->toProvider(elavon_money(31000)))->toBe(['amount' => '31000', 'currencyCode' => 'HUF'])
        ->and($amounts->toProvider(elavon_money(1750, 'EUR')))->toBe(['amount' => '17.50', 'currencyCode' => 'EUR'])
        ->and($amounts->toProvider(elavon_money(5, 'EUR')))->toBe(['amount' => '0.05', 'currencyCode' => 'EUR'])
        ->and($amounts->fromProvider(['amount' => '31000.00', 'currencyCode' => 'HUF'], elavon_money(1)->currency)?->amountMinor)->toBe(31000)
        ->and($amounts->fromProvider(['amount' => '17.50', 'currencyCode' => 'EUR'], elavon_money(1, 'EUR')->currency)?->amountMinor)->toBe(1750)
        // more decimals than the currency has, another currency, a float: no evidence
        ->and($amounts->fromProvider(['amount' => '17.505', 'currencyCode' => 'EUR'], elavon_money(1, 'EUR')->currency))->toBeNull()
        ->and($amounts->fromProvider(['amount' => '17.50', 'currencyCode' => 'USD'], elavon_money(1, 'EUR')->currency))->toBeNull()
        ->and($amounts->fromProvider(['amount' => 17.5, 'currencyCode' => 'EUR'], elavon_money(1, 'EUR')->currency))->toBeNull();
});

it('minden egész összeg oda-vissza ugyanaz marad (tulajdonság)', function () {
    $amounts = new ElavonAmounts;

    foreach (['HUF', 'EUR'] as $code) {
        for ($i = 0; $i < 200; $i++) {
            $minor = random_int(0, 999_999_999);
            $money = elavon_money($minor, $code);

            expect($amounts->fromProvider($amounts->toProvider($money), $money->currency)?->amountMinor)->toBe($minor);
        }
    }
});

it('a terhelés kereskedő által kezdeményezett, a mentett kártyán, a műveletből származtatott hivatkozással', function () {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/transactions' => Http::response(elavon_sale(), 201),
    ]);

    $result = elavon_gateway()->confirmOffSession(new OffSessionRequest(
        amount: elavon_money(31000), customerReference: 'shopper0001', paymentMethodToken: 'card0001',
        mandateReference: 'mandate-ours', idempotencyKey: 'payment:p1:1',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->reference)->toBe('sale0001aaaabbbbcccc')
        ->and($result->settledAt?->toIso8601String())->toBe('2026-11-01T10:00:01+00:00');

    Http::assertSent(function (Request $request): bool {
        if ($request->method() !== 'POST') {
            return false;
        }

        $body = $request->data();

        return $body['shopperInteraction'] === 'merchantInitiated'
            && $body['credentialOnFileType'] === 'recurring'
            && $body['storedCard'] === 'card0001'
            && $body['total'] === ['amount' => '31000', 'currencyCode' => 'HUF']
            && str_starts_with((string) $body['customReference'], 'vpsale')
            && $request->hasHeader('Accept-Version', '1')
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('sandboxalias:sk_sandbox_testing_000'));
    });
});

it('ha a keresés nem tud dönteni, nem ír — sem hibára, sem szűrőt figyelmen kívül hagyó listára', function (int $status, array $body) {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response($body, $status),
        ELAVON_BASE.'/transactions' => Http::response(elavon_sale(), 201),
    ]);

    // The lookup is the only guard against a second charge (no idempotency
    // header): anything but a 200 honouring the filter is "could not tell".
    expect(fn () => elavon_gateway()->confirmOffSession(new OffSessionRequest(
        amount: elavon_money(31000), customerReference: 'shopper0001', paymentMethodToken: 'card0001',
        mandateReference: 'm', idempotencyKey: 'payment:p2:1',
    )))->toThrow(GatewayCallFailed::class);

    Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');
})->with([
    'a szűrő elutasítva (400)' => [400, ['status' => 400, 'failures' => [['code' => 'filterParseFailure']]]],
    'jogosulatlan (401)' => [401, ['status' => 401]],
    'szerverhiba (500)' => [500, []],
    'a szűrő figyelmen kívül hagyva' => [200, ['items' => [['id' => 'other0001', 'customReference' => 'vpsalesomeoneelse']]]],
]);

it('az időtúllépés után megtalált tranzakció az eredmény, nincs második terhelés', function () {
    $captured = [];
    Http::fake(function (Request $request) use (&$captured) {
        if ($request->method() === 'POST') {
            throw new ConnectionException('timed out');
        }

        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $captured[] = $request->url();
        $reference = substr((string) ($query['filter'] ?? ''), strlen('customReference_eq_'));

        return count($captured) === 1
            ? Http::response(['items' => []])
            : Http::response(['items' => [elavon_sale(['customReference' => $reference])]]);
    });

    $result = elavon_gateway()->confirmOffSession(new OffSessionRequest(
        amount: elavon_money(31000), customerReference: 'shopper0001', paymentMethodToken: 'card0001',
        mandateReference: 'm', idempotencyKey: 'payment:p3:1',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and(count($captured))->toBe(2);
});

it('az elutasítás oka a mag szavával jön vissza', function () {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/transactions' => Http::response(elavon_sale([
            'state' => 'declined', 'isAuthorized' => false,
            'failures' => [['code' => 'declinedByIssuer', 'description' => 'x'], ['code' => 'stolenCardPickUp', 'description' => 'y']],
        ]), 201),
    ]);

    $result = elavon_gateway()->confirmOffSession(new OffSessionRequest(
        amount: elavon_money(31000), customerReference: 'shopper0001', paymentMethodToken: 'card0001',
        mandateReference: 'm', idempotencyKey: 'payment:p4:1',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Failed)
        ->and($result->failureCode)->toBe(GatewayFailure::CardStolen->value);
});

it('más összegű válasz ellentmondás, nem siker', function () {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/transactions' => Http::response(elavon_sale(['total' => ['amount' => '3100', 'currencyCode' => 'HUF']]), 201),
    ]);

    expect(fn () => elavon_gateway()->confirmOffSession(new OffSessionRequest(
        amount: elavon_money(31000), customerReference: 'shopper0001', paymentMethodToken: 'card0001',
        mandateReference: 'm', idempotencyKey: 'payment:p5:1',
    )))->toThrow(GatewayContradiction::class);
});

it('elszámolt fizetést refunddal, el nem számoltat teljes összegben voiddal ad vissza, részlegeset később', function (string $state, ?string $type, int $amount) {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc' => Http::response(elavon_sale(['state' => $state])),
        ELAVON_BASE.'/transactions' => fn (Request $request) => Http::response([
            'id' => 'back0001', 'type' => $request->data()['type'], 'state' => $request->data()['type'] === 'void' ? 'authorized' : 'captured',
            'isAuthorized' => true, 'parentTransaction' => ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc',
            'total' => $request->data()['total'] ?? null, 'createdAt' => '2026-11-02T09:00:00.000Z',
        ], 201),
    ]);

    $request = new RefundRequest(paymentReference: 'sale0001aaaabbbbcccc', amount: elavon_money($amount), idempotencyKey: 'refund:r1');

    if ($type === null) {
        expect(fn () => elavon_gateway()->refund($request))->toThrow(GatewayCallFailed::class);
        Http::assertNotSent(fn (Request $r): bool => $r->method() === 'POST');

        return;
    }

    $result = elavon_gateway()->refund($request);

    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->data()['type'] === $type && $r->data()['parentTransaction'] === 'sale0001aaaabbbbcccc');
    expect($result->reference)->toBe('back0001')
        // a void is final at once; a refund is money back only once it settles
        ->and($result->status)->toBe($type === 'void' ? PaymentIntentStatus::Succeeded : PaymentIntentStatus::Processing);
})->with([
    'elszámolt → refund' => ['settled', 'refund', 10000],
    'el nem számolt, teljes → void' => ['captured', 'void', 31000],
    'el nem számolt, részleges → később' => ['captured', null, 10000],
]);

it('a visszakérdezés más összegre vagy ismeretlen tranzakcióra nem bizonyíték', function () {
    Http::fake([
        ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc' => Http::response(elavon_sale()),
        ELAVON_BASE.'/transactions/missing0001' => Http::response(['status' => 404, 'failures' => [['code' => 'notFound']]], 404),
    ]);

    expect(elavon_gateway()->findPaymentIntent('sale0001aaaabbbbcccc', elavon_money(31000))?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and(elavon_gateway()->findPaymentIntent('sale0001aaaabbbbcccc', elavon_money(30000)))->toBeNull()
        ->and(elavon_gateway()->findPaymentIntent('missing0001', elavon_money(31000)))->toBeNull();
});

it('a kártyát az Elavon hosztolt oldalán menti, 3DS-sel, és a mentett kártyát a szolgáltatótól olvassa vissza', function () {
    Http::fake([
        ELAVON_BASE.'/shoppers?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/shoppers' => Http::response(['id' => 'shopper0001'], 201),
        ELAVON_BASE.'/payment-method-sessions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/payment-method-sessions' => Http::response([
            'id' => 'pms0001', 'url' => 'https://hpp.sandbox.elavonpayments.com/pms0001',
            'shopper' => ELAVON_BASE.'/shoppers/shopper0001', 'expiresAt' => now()->addHours(23)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ], 201),
        ELAVON_BASE.'/payment-method-sessions/pms0001' => Http::response([
            'id' => 'pms0001', 'shopper' => ELAVON_BASE.'/shoppers/shopper0001', 'storedCard' => ELAVON_BASE.'/stored-cards/card0001',
            'expiresAt' => now()->addHours(22)->utc()->format('Y-m-d\TH:i:s.v\Z'),
        ]),
        ELAVON_BASE.'/stored-cards/card0001' => Http::response([
            'id' => 'card0001', 'shopper' => ELAVON_BASE.'/shoppers/shopper0001', 'deletedAt' => null,
            'card' => ['last4' => '1119', 'scheme' => 'Visa', 'brand' => 'Visa Credit', 'expirationMonth' => 12, 'expirationYear' => 2030, 'issuingCountry' => 'HUN'],
        ]),
    ]);

    $gateway = elavon_gateway();
    $shopper = $gateway->createCustomer(new GatewayCustomerRequest('customer-1', 'anna@example.test', 'customer:customer-1:test'));
    $session = $gateway->createCheckoutSession(new CheckoutSessionRequest(
        customerReference: $shopper, successUrl: 'https://app.example/ok', cancelUrl: 'https://app.example/cancel',
        checkoutId: 'checkout-1', idempotencyKey: 'checkout:checkout-1', consentText: 'x',
    ));

    expect($shopper)->toBe('shopper0001')
        ->and($session->status)->toBe(CheckoutStatus::Open)
        ->and($session->url)->toBe('https://hpp.sandbox.elavonpayments.com/pms0001');

    Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && str_ends_with($r->url(), '/payment-method-sessions')
        && $r->data()['hppType'] === 'fullPageRedirect' && $r->data()['doThreeDSecure'] === true
        && str_starts_with((string) $r->data()['customReference'], 'vpcheckout'));

    $found = $gateway->findCheckoutSession('pms0001');
    $setup = $gateway->findSetup('pms0001');

    expect($found?->status)->toBe(CheckoutStatus::Complete)
        ->and($found?->setupReference)->toBe('pms0001')
        ->and($setup?->usable())->toBeTrue()
        ->and($setup?->paymentMethodToken)->toBe('card0001')
        ->and($setup?->customerReference)->toBe('shopper0001')
        ->and($setup?->brand)->toBe('visa')
        ->and($setup?->lastFour)->toBe('1119')
        ->and($setup?->expMonth)->toBe(12)
        ->and($setup?->expYear)->toBe(2030);
});

it('az értesítést a mag eseményévé fordítja, és a feed a kártyaoldalakat is jelenti', function () {
    Http::fake([
        ELAVON_BASE.'/notifications?*' => Http::response(['items' => [[
            'href' => ELAVON_BASE.'/notifications/note0001', 'id' => 'note0001', 'eventType' => 'saleSettled',
            'resourceType' => 'transaction', 'resource' => ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc',
            'createdAt' => '2026-11-01T10:05:00.000Z',
        ]]]),
        ELAVON_BASE.'/payment-method-sessions?*' => Http::response(['items' => [[
            'id' => 'pms0001', 'customReference' => 'vpcheckoutabc', 'storedCard' => ELAVON_BASE.'/stored-cards/card0001',
            'shopper' => ELAVON_BASE.'/shoppers/shopper0001', 'modifiedAt' => '2026-11-01T10:01:00.000Z',
        ], [
            'id' => 'pms0002', 'customReference' => 'vpportalabc', 'storedCard' => ELAVON_BASE.'/stored-cards/card0002',
            'shopper' => ELAVON_BASE.'/shoppers/shopper0001', 'modifiedAt' => '2026-11-01T10:02:00.000Z',
        ], [
            'id' => 'pms0003', 'customReference' => 'someone-else', 'storedCard' => ELAVON_BASE.'/stored-cards/card0003',
            'modifiedAt' => '2026-11-01T10:03:00.000Z',
        ]]]),
    ]);

    $batch = elavon_gateway()->notificationsSince(now()->subHour());
    $polled = $batch->notifications;
    $events = array_map(fn ($n) => [$n->event->type, $n->event->objectReference, $n->event->relatedReference], $polled);

    expect($batch->complete)->toBeTrue();

    expect($events)->toBe([
        ['elavon.checkout.completed', 'pms0001', 'shopper0001'],
        ['elavon.card.saved', 'pms0002', 'shopper0001'],
        ['elavon.saleSettled', 'sale0001aaaabbbbcccc', null],
    ])->and($polled[2]->event->id)->toBe('note0001');
});

it('ami nincs a szerződésben, azt kimondva elutasítja', function () {
    expect(fn () => elavon_gateway()->createPaymentIntent(new PaymentIntentRequest(elavon_money(100), 'shopper0001', 'k', 'card0001')))
        ->toThrow(GatewayCallFailed::class);
});

it('a kapcsolatpróba csak olvas, és a mag szavával válaszol', function () {
    Http::fake([ELAVON_BASE.'/merchants' => Http::sequence()->push(['items' => [['id' => 'm1']]])->push(['status' => 401], 401)]);

    expect(elavon_gateway()->checkConnection())->toBe(ConnectionOutcome::Ok)
        ->and(elavon_gateway()->checkConnection())->toBe(ConnectionOutcome::AuthFailed);
});

it('fiók nélkül egy hívást sem indít', function () {
    DB::table('gateway_accounts')->where('provider', 'elavon')->delete();
    Http::fake();

    expect(fn () => elavon_gateway()->findPaymentIntent('sale0001aaaabbbbcccc', elavon_money(1)))->toThrow(RuntimeException::class);
    Http::assertNothingSent();
});

it('a rés dönt a világról: éles rés kapcsoló nélkül, sandbox rés éles hoszttal — nem indul', function () {
    config()->set('ventpay.payments.elavon.live_secret_key', 'sk_production');
    expect(fn () => ElavonCredentials::assertBootable(false))->toThrow(RuntimeException::class, 'PAYMENTS_LIVE=false');

    config()->set('ventpay.payments.elavon.live_secret_key', '');
    config()->set('ventpay.payments.elavon.sandbox_base_url', 'https://api.eu.convergepay.com');
    expect(fn () => ElavonCredentials::assertBootable(false))->toThrow(RuntimeException::class)
        ->and(ElavonCredentials::configuredForTestMode())->toBeFalse();

    config()->set('ventpay.payments.elavon.sandbox_base_url', ELAVON_BASE);
    ElavonCredentials::assertBootable(false);
    expect(ElavonCredentials::configuredForTestMode())->toBeTrue();
});

it('a regisztráció a szolgáltatótól kérdezi a kereskedőt, és a demó-jelzőt a réshez méri', function () {
    DB::table('gateway_accounts')->where('provider', 'elavon')->delete();
    Http::fake([
        ELAVON_BASE.'/merchants' => Http::sequence()
            ->push(['items' => [['id' => 'merchantprod01', 'legalName' => 'Venture CO Group Kft.', 'isDemo' => false]]])
            ->push(['items' => [['id' => 'merchantdemo01', 'legalName' => 'Venture CO Group Kft.', 'isDemo' => true]]]),
        ELAVON_BASE.'/processor-accounts' => Http::response(['items' => [['settlementCurrencyCode' => 'HUF', 'isThreeDSecureEnabled' => true]]]),
    ]);

    $registration = app(GatewayAccountRegistration::class);

    expect(fn () => $registration->register('elavon'))->toThrow(RuntimeException::class, 'production merchant');
    expect($registration->register('elavon'))->toBe('merchantdemo01');

    $row = DB::table('gateway_accounts')->where('provider', 'elavon')->first();

    expect($row->external_account_id)->toBe('merchantdemo01')
        ->and((bool) $row->livemode)->toBeFalse()
        ->and($row->display_name)->toBe('Venture CO Group Kft. (HUF)')
        ->and(DB::table('audit_logs')->where('action', 'gateway_account.registered')->count())->toBe(1);
});

it('ha a feed egy listája nem olvasható, a köteg hiányosnak mondja magát', function () {
    Http::fake([
        ELAVON_BASE.'/notifications?*' => Http::response(['items' => [], 'nextPageToken' => '']),
        ELAVON_BASE.'/payment-method-sessions?*' => Http::response(['status' => 400], 400),
    ]);

    expect(elavon_gateway()->notificationsSince(now()->subHour())->complete)->toBeFalse();
});

it('el nem számolt, még nem végleges állapotú fizetés visszatérítése később próbálható, nem végleges elutasítás', function () {
    Http::fake([
        ELAVON_BASE.'/transactions?*' => Http::response(['items' => []]),
        ELAVON_BASE.'/transactions/sale0001aaaabbbbcccc' => Http::response(elavon_sale(['state' => 'settlementDelayed'])),
    ]);

    try {
        elavon_gateway()->refund(new RefundRequest('sale0001aaaabbbbcccc', elavon_money(31000), 'refund:r9'));
        $failure = null;
    } catch (GatewayCallFailed $e) {
        $failure = $e->failure;
    }

    expect($failure)->toBe(GatewayFailure::TemporarilyUnavailable);
});

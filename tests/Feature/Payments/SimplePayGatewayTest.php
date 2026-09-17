<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A MÁSODIK gateway adapter — a fázis lakmusztesze (fejlesztési terv M6).
 *
 * A tiltás a packet promptjában: „egyetlen sor sem változik a Payments/Domain
 * vagy a Billing modulban". Nem is változott. Ami változott, az az M6.0-ban
 * történt, ez előtt: a képességlista olvashatóvá vált — és pont ez az, ami
 * ettől az adaptertől különbözik.
 *
 * Minden hívás hamis HTTP-n megy; valódi hálózat tesztben tilos.
 */
const SIMPLEPAY_SECRET = 'ventpay-testing-simplepay-secret-0001';

const SIMPLEPAY_HOST = 'https://sandbox.simplepay.hu/payment/v2';

/**
 * A szolgáltató válasza, a SAJÁT aláírásával — mert az adapter ellenőrzi.
 *
 * @param  array<string, mixed>  $body
 */
function simplepay_reply(array $body, int $status = 200): callable
{
    return function () use ($body, $status) {
        $raw = (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return Http::response($raw, $status, [
            'Signature' => base64_encode(hash_hmac('sha384', $raw, SIMPLEPAY_SECRET, true)),
        ]);
    };
}

function simplepay_gateway(): PaymentGateway
{
    app()->forgetInstance(PaymentGateway::class);

    return app(PaymentGateway::class);
}

beforeEach(function () {
    config()->set('ventpay.payments.driver', 'simplepay');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.simplepay.merchant', 'TESZTMERCHANT');
    config()->set('ventpay.payments.simplepay.secret', SIMPLEPAY_SECRET);
    config()->set('ventpay.payments.simplepay.endpoint', SIMPLEPAY_HOST);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'simplepay',
        'external_account_id' => 'TESZTMERCHANT',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->huf = new Currency('HUF', 0);
    $this->gateway = simplepay_gateway();
});

it('a fizetés indítása ALÁÍRT kérést küld, és a fizetőoldalra irányít', function () {
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'paymentUrl' => SIMPLEPAY_HOST.'/pay/9912345',
    ])]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    ));

    expect($result->reference)->toBe('9912345')
        // Nem `Processing`: a vevő még nem fizetett, csak van hova küldeni.
        ->and($result->status)->toBe(PaymentIntentStatus::RequiresAction)
        ->and($result->requiresActionUrl)->toBe(SIMPLEPAY_HOST.'/pay/9912345');

    Http::assertSent(function ($request): bool {
        $body = $request->body();

        // Az aláírás a NYERS törzsre megy, és a törzs forintot mond, nem
        // fillért.
        expect($request->header('Signature')[0])
            ->toBe(base64_encode(hash_hmac('sha384', $body, SIMPLEPAY_SECRET, true)))
            ->and($body)->toContain('"total":"31000"')
            ->and($body)->toContain('"merchant":"TESZTMERCHANT"');

        return true;
    });
});

it('a VÁLASZ aláírását is ellenőrzi — egy aláíratlan felelet nem bizonyíték', function () {
    // Az adapter, ami a bejövő értesítést ellenőrzi, majd egy aláíratlan
    // választ elhisz, a lyukat odébb tette, nem betömte. És pont ez az a
    // válasz, amiért a negyedik tiltás visszaküld a szolgáltatóhoz.
    Http::fake([SIMPLEPAY_HOST.'/start' => Http::response(
        (string) json_encode(['transactionId' => '9912345', 'paymentUrl' => SIMPLEPAY_HOST.'/pay/1']),
        200,
    )]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    )))->toThrow(GatewayCallFailed::class, 'signature did not match');
});

it('IDEGEN fizetőoldalra nem irányít', function () {
    // Egy átirányítás, amit az adapter megnézés nélkül továbbad, a MI linkünk
    // egy fizető vevő előtt.
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply([
        'transactionId' => '9912345',
        'paymentUrl' => 'https://simplepay.hu.attacker.example/pay/9912345',
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    )))->toThrow(GatewayCallFailed::class, 'not its own');
});

it('MÁS ÖSSZEGŰ visszatérítést ELLENTMONDÁSNAK nevez, nem sikernek', function () {
    Http::fake([SIMPLEPAY_HOST.'/refund' => simplepay_reply([
        'transactionId' => 're_1',
        'currency' => 'HUF',
        // Tízezret kértünk, ötezret adott vissza.
        'refundTotal' => '5000',
        'status' => 'FINISHED',
    ])]);

    expect(fn () => $this->gateway->refund(new RefundRequest(
        paymentReference: 'vp-1',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'ref-1',
    )))->toThrow(GatewayContradiction::class);
});

it('a KIEGYENLÍTÉSI RIPORTOT elutasítja — ez a különbség, amiért a packet készült', function () {
    // A szolgáltatónak nincs a rekonciliáció által olvasott alakú főkönyvi
    // exportja. Egy üres oldal azt állítaná, hogy szerinte nem történt semmi,
    // és minden helyi fizetésünk eltéréssé válna.
    expect(fn () => $this->gateway->balanceTransactions(now()->subDay(), now()))
        ->toThrow(UnsupportedCapability::class);
});

it('KÁRTYATÁROLÁST fizetés nélkül nem ígér', function () {
    // A szolgáltatónál a kártya egy VALÓDI fizetés mellékhatásaként lesz újra
    // terhelhető. Egy kitalált hivatkozás itt olyan sort tenne a tábláinkba,
    // amiről a szolgáltató sosem hallott, és a megújításnál derülne ki.
    expect(fn () => $this->gateway->createSetupIntent(new SetupIntentRequest(customerReference: 'cus_1', idempotencyKey: 'seti-1')))
        ->toThrow(GatewayCallFailed::class, 'zero-amount setup');
});

it('LEMONDÁST nem hazudik', function () {
    // A fizetőoldal a szolgáltató óráján jár le, és nincs hívás, ami ezt
    // előrehozná. Egy jelentett lemondás, ami nem történt meg, élve hagyja a
    // kihívást — a vevő kifizethet egy bizonylatot, amit már leírtunk.
    expect(fn () => $this->gateway->cancelPaymentIntent('9912345', 'idem-1'))
        ->toThrow(GatewayCallFailed::class, 'offers no cancel call');
});

it('ISMERETLEN állapotot nem nevez BUKÁSNAK', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345',
            'orderRef' => 'vp-1',
            'currency' => 'HUF',
            'total' => '31000',
            'status' => 'VALAMI_UJ',
        ]],
    ])]);

    // Egy ismeretlen szó miatt bukottnak jelentett fizetés dupla terhelés,
    // ami a behajtási létrára vár.
    expect($this->gateway->findPaymentIntent('vp-1', Money::of(31_000, $this->huf))?->status)
        ->toBe(PaymentIntentStatus::Unknown);
});

it('MÁS ÖSSZEGRŐL szóló választ nem fogad el bizonyítéknak', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345',
            'orderRef' => 'vp-1',
            'currency' => 'HUF',
            'total' => '29000',
            'status' => 'FINISHED',
        ]],
    ])]);

    // Az adapter az egyetlen réteg, ami a kérdést és a választ együtt látja.
    expect($this->gateway->findPaymentIntent('vp-1', Money::of(31_000, $this->huf)))->toBeNull();
});

it('MÁS DEVIZÁRÓL szóló választ sem', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345',
            'orderRef' => 'vp-1',
            'currency' => 'EUR',
            'total' => '31000',
            'status' => 'FINISHED',
        ]],
    ])]);

    expect($this->gateway->findPaymentIntent('vp-1', Money::of(31_000, $this->huf)))->toBeNull();
});

it('a SZOLGÁLTATÓ hibakódját a MAG szótárára fordítja', function () {
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply(['errorCodes' => [2064]])]);

    try {
        $this->gateway->createPaymentIntent(new PaymentIntentRequest(
            amount: Money::of(31_000, $this->huf),
            customerReference: 'cus_1',
            idempotencyKey: 'vp-1',
        ));

        $this->fail('A hívásnak el kellett volna szállnia.');
    } catch (GatewayCallFailed $e) {
        // A hetedik tiltás: szolgáltató-specifikus érték nem kerül a mag fölé.
        expect($e->failure->value)->toBe('insufficient_funds')
            ->and($e->getMessage())->not->toContain('SimplePay');
    }
});

it('az ESEMÉNY típusa a szolgáltató nevét viseli, mert a tábla közös', function () {
    $event = $this->gateway->parseEvent((string) json_encode([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]));

    expect($event->id)->toBe('9912345')
        ->and($event->type)->toBe('simplepay.finished')
        ->and($event->objectReference)->toBe('vp-1');
});

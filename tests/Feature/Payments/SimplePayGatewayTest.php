<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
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
    $this->context->bind($this->tenant->id, Mode::Test);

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

it('IDEGEN fizetőoldalra nem irányít', function (string $elsewhere) {
    // Egy átirányítás, amit az adapter megnézés nélkül továbbad, a MI linkünk
    // egy fizető vevő előtt.
    //
    // DATASET, nem hurok. A hurkos alak ugyanazt a választ mérte kétszer: a
    // Laravel `Http::fake()` ugyanarra az URL-mintára másodszor regisztrált
    // stubot nem cseréli le, az ELSŐ illeszkedőt adja vissza — tehát a második
    // eset soha nem futott le, és egy `str_contains`-re lazított
    // hoszt-ellenőrzés zölden átment rajta.
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply([
        'transactionId' => '9912345',
        'paymentUrl' => $elsewhere,
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    )))->toThrow(GatewayCallFailed::class, 'not its own');
})->with([
    // Az első csak a naiv UTÓTAG-keresést töri.
    'idegen domain a végén' => 'https://simplepay.hu.attacker.example/pay/9912345',
    // A második az, ami számít: a várt hoszt a támadó hosztjának ELŐTAGJA,
    // tehát egy részszöveges egyezés átengedné.
    'a várt hoszt előtagként' => 'https://sandbox.simplepay.hu.attacker.example/pay/9912345',
    // És a harmadik alak, ami egy `str_ends_with`-re lazított ellenőrzésen
    // menne át: a várt hoszt a támadó hosztjának UTÓTAGJA.
    'a várt hoszt utótagként' => 'https://evilsandbox.simplepay.hu/pay/9912345',
]);

it('NEM HTTPS fizetőoldalra sem irányít, azonos hoszt mellett sem', function () {
    // A hoszt-ellenőrzés ezt NEM fedi: ugyanaz a hoszt, más séma. A
    // séma-ellenőrzés az egyetlen, ami megfogja — és a metódus saját kommentje
    // mondja ki, mi a tét: a kártyaadata mindenkinek, aki követi a linket.
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply([
        'transactionId' => '9912345',
        'paymentUrl' => 'http://sandbox.simplepay.hu/pay/9912345',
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
    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf))?->status)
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
    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf)))->toBeNull();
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

    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf)))->toBeNull();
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

it('az ESEMÉNY típusa a szolgáltató nevét viseli, és a MAG által claimelt hivatkozást', function () {
    $event = $this->gateway->parseEvent((string) json_encode([
        'transactionId' => '9912345',
        'orderRef' => 'vp-1',
        'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]));

    // A hivatkozás az, amit a `reference()` ad vissza — a tranzakció
    // azonosítója. A megrendelés hivatkozását adva minden értesítés
    // feloldhatatlan lenne: öt újrapróbálás, aztán dead letter, azon az
    // EGYETLEN értesítésen, amit ez a szolgáltató küld.
    expect($event->type)->toBe('simplepay.finished')
        ->and($event->objectReference)->toBe('9912345');
});

it('az esemény AZONOSÍTÓJA a bitazonos újraküldésre stabil, a MÁSIK állapotra más', function () {
    // Két munka, ami széthúz: STABIL, hogy egy újraküldött értesítés
    // duplikátum legyen, és ÉRTESÍTÉSENKÉNT EGYEDI, hogy a második valódi — a
    // pénz beérkezése egy engedélyezés után — ne nyelődjön el. A szolgáltató
    // egy tranzakcióról többször értesít, és a `(szolgáltató, esemény-id)`
    // egyedi index eldobja, ami ismétlődik.
    $authorized = (string) json_encode([
        'transactionId' => '9912345', 'orderRef' => 'vp-1', 'status' => 'AUTHORIZED',
        'finishDate' => '2026-04-01T10:00:00+02:00',
    ]);
    $finished = (string) json_encode([
        'transactionId' => '9912345', 'orderRef' => 'vp-1', 'status' => 'FINISHED',
        'finishDate' => '2026-04-01T10:05:00+02:00',
    ]);

    expect($this->gateway->parseEvent($authorized)->id)
        ->toBe($this->gateway->parseEvent($authorized)->id)
        ->and($this->gateway->parseEvent($finished)->id)
        ->not->toBe($this->gateway->parseEvent($authorized)->id);
});

it('az ENGEDÉLYEZÉS nem kiegyenlítés', function () {
    // Egy foglalás nem beérkezett pénz, és ez az adapter nem tud capture-t —
    // nem is deklarál `delayed_capture`-t. Kiegyenlítettnek olvasva a bizonylat
    // rendezett lenne, a ledger bevételt könyvelne, a zárolás pedig napokon
    // belül lejárna; és `payout_reporting` híján semmi nem találná meg.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345', 'currency' => 'HUF', 'total' => '31000',
            'status' => 'AUTHORIZED',
        ]],
    ])]);

    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf))?->status)
        ->toBe(PaymentIntentStatus::Processing);
});

it('a VISSZATÉRÍTÉS a SAJÁT hivatkozását küldi el, nem a fizetését', function () {
    // Enélkül a `findRefund()` később olyan azonosítóval kérdez, amit a
    // szolgáltató sosem kapott meg: egy időtúllépéses visszatérítés örökre
    // `unknown` marad, és rekonciliáció sincs, ami megtalálná.
    Http::fake([SIMPLEPAY_HOST.'/refund' => simplepay_reply([
        'transactionId' => 're_1', 'currency' => 'HUF', 'refundTotal' => '10000', 'status' => 'FINISHED',
    ])]);

    $this->gateway->refund(new RefundRequest(
        paymentReference: 'vp-1',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'ref-1',
    ));

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"orderRef":"ref-1"')
        && str_contains($request->body(), '"originalOrderRef":"vp-1"'));
});

it('a VÁLASZ nem lehet a saját kérésünk visszatükrözve', function () {
    // Mindkét irány ugyanazzal a kulccsal és konstrukcióval van aláírva, tehát
    // egy érvényes (törzs, aláírás) pár az egyik irányban érvényes a másikban
    // is — és aki a választ ki tudja cserélni, az pont az, aki a kérést látja.
    // Mérve: a kérést válaszként visszajátszva egy visszatérítés, ami a
    // szolgáltatóig el sem jutott, „elfogadva, folyamatban" lett.
    Http::fake(function ($request) {
        $raw = $request->body();

        return Http::response($raw, 200, [
            'Signature' => base64_encode(hash_hmac('sha384', $raw, SIMPLEPAY_SECRET, true)),
        ]);
    });

    expect(fn () => $this->gateway->refund(new RefundRequest(
        paymentReference: 'vp-1',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'ref-1',
    )))->toThrow(GatewayCallFailed::class, 'carried our own request back');
});

it('a SÓ kérésenként más, és elég hosszú', function () {
    Http::fake([SIMPLEPAY_HOST.'/cardcancel' => simplepay_reply(['status' => 'FINISHED'])]);

    $this->gateway->detachPaymentMethod('card_1');
    $this->gateway->detachPaymentMethod('card_2');

    $salts = [];

    Http::assertSent(function ($request) use (&$salts): bool {
        /** @var array<string, mixed> $body */
        $body = json_decode($request->body(), true);
        $salts[] = (string) ($body['salt'] ?? '');

        return true;
    });

    expect($salts)->toHaveCount(2)
        ->and($salts[0])->not->toBe($salts[1])
        ->and(strlen($salts[0]))->toBe(32);
});

it('ÉLES végpont + TESZT fiók: a kapu megszólal', function () {
    // A dokumentált katasztrófa: valódi pénz egy teszt-fiók mellett. És ez
    // KIZÁRÓLAG akkor derül ki, ha a `credentialIsLive()` igazat ad az éles
    // hosztra — mérve, az éles ág teljesen fedetlen volt: a
    // `'secure.simplepay.hu' => true` sort `false`-ra írva, sőt az egész
    // hoszt-alapú leképzést a javítás előtti részsztring-keresésre
    // visszacserélve is zöld maradt minden. A sandbox-ág elrontása hangosan
    // bukik; ez csendben engedett volna át.
    config()->set('ventpay.payments.simplepay.endpoint', 'https://secure.simplepay.hu/payment/v2');

    // A `beforeEach` fiókja `livemode = false`.
    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(RuntimeException::class, 'is a live key');
});

it('ISMERETLEN végpont-hoszton meg sem szólal', function () {
    // A részsztring-keresés `sandbox`-ra átengedte a
    // `https://secure.simplepay.hu/payment/v2?trace=sandbox` alakot: éles pénz
    // egy teszt-fiók mellett, pont azon a kapun át, ami ezt fogná.
    config()->set('ventpay.payments.simplepay.endpoint', 'https://valami.mas.example/payment/v2');

    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(RuntimeException::class, 'neither the live nor the sandbox');
});

it('OLVASHATATLAN dátum a LEGRÉGEBBI, nem a mi óránk', function () {
    // Két hiba egy helyen. A `Carbon::parse` a `tomorrow`-t is elfogadja — az
    // eredmény pedig a `provider_created_at`, ami a „van-e már újabb
    // feldolgozva" ellenőrzés sorrendje —, és ha nem tudjuk elolvasni, a
    // kézenfekvő `now()` ugyanoda vezet: az értesítés MINDENNÉL újabbnak
    // látszik, és elnyeli a valódiakat. Az epoch a biztonságos irány, és a
    // Stripe adapter ugyanezt mondja ugyanerről a mezőről.
    foreach (['+10 years', 'tomorrow', 'akarmi', ''] as $unreadable) {
        $event = $this->gateway->parseEvent((string) json_encode([
            'transactionId' => '9912345', 'orderRef' => 'vp-1', 'status' => 'FINISHED',
            'finishDate' => $unreadable,
        ]));

        expect(Carbon::parse($event->occurredAt)->getTimestamp())->toBe(0, $unreadable);
    }
});

it('a szolgáltató TÖBBFÉLE dátumalakját olvassa', function () {
    // `Z`, tört másodperc, eltolás — a szolgáltató bármelyiket küldheti, és a
    // szigorú lista a `now()`-ra esne mindegyiknél, ami az előző teszt hibája.
    foreach ([
        '2026-04-01T10:00:00+02:00' => '2026-04-01T08:00:00+00:00',
        '2026-04-01T08:00:00Z' => '2026-04-01T08:00:00+00:00',
        '2026-04-01T08:00:00.123Z' => '2026-04-01T08:00:00+00:00',
        // Tört másodperc ELTOLÁSSAL: ezt csak egyetlen formátum olvassa, és a
        // törlése korábban semmit nem buktatott.
        '2026-04-01T10:00:00.123+02:00' => '2026-04-01T08:00:00+00:00',
        '2026-04-01 08:00:00' => '2026-04-01T08:00:00+00:00',
    ] as $sent => $expected) {
        $event = $this->gateway->parseEvent((string) json_encode([
            'transactionId' => '9912345', 'orderRef' => 'vp-1', 'status' => 'FINISHED',
            'finishDate' => $sent,
        ]));

        expect(Carbon::parse($event->occurredAt)->utc()->toIso8601String())->toBe($expected, $sent);
    }
});

it('az esemény AZONOSÍTÓJA az IDŐT is beleszámolja', function () {
    // Két azonos állapotú, más idejű értesítés két esemény. Enélkül a
    // másodikat az egyediségi index csendben eldobná.
    $at = fn (string $time): string => $this->gateway->parseEvent((string) json_encode([
        'transactionId' => '9912345', 'orderRef' => 'vp-1', 'status' => 'FINISHED',
        'finishDate' => $time,
    ]))->id;

    expect($at('2026-04-01T10:00:00+02:00'))->not->toBe($at('2026-04-01T10:05:00+02:00'));
});

it('a QUERY a HELYES névtérbe teszi az azonosítót', function () {
    // Az adapter két névteret gyárt — mi `orderRef`-fel hozunk létre, ő
    // `transactionId`-t ad vissza —, és aztán összekeverte őket: a fizetés
    // olvasása a szolgáltatói azonosítót a MI mezőnkbe tette. A szolgáltató
    // ilyen megrendelést nem ismer, tehát a válasz üres, tehát a fizetést soha
    // nem lehetett megerősíteni. A webhook eljutott a feldolgozóig, és három
    // sorral lejjebb halt meg — ugyanaz a kiegyenlítetlen számla.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345', 'currency' => 'HUF', 'total' => '31000', 'status' => 'FINISHED',
        ]],
    ])]);

    $this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf));

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"transactionIds":["9912345"]'));

    // A visszatérítés viszont a MI hivatkozásunkkal jött létre, tehát azt a
    // mezőt kell kérdezni.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => 're_1', 'currency' => 'HUF', 'refundTotal' => '10000', 'status' => 'FINISHED',
        ]],
    ])]);

    $this->gateway->findRefund('vp-1', 'ref-1', Money::of(10_000, $this->huf));

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"orderRefs":["ref-1"]'));
});

it('DEVIZA nélküli összeg nem bizonyíték', function () {
    // Az echo nem egyezés — és a meg sem nevezett deviza nem egyetértés. A
    // várt devizában értelmezve egy euró-összeg forintként kerülne a
    // bizonylat mellé.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [['transactionId' => '9912345', 'total' => '31000', 'status' => 'FINISHED']],
    ])]);

    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf)))->toBeNull();
});

it('OLVASHATATLAN összegből nem szökik ki idegen kivétel', function () {
    // A `findPaymentIntent` hívója `null`-t vagy `GatewayCallFailed`-et vár.
    // Egy `InvalidArgumentException` — vagy a túlcsordulás `TypeError`-ja —
    // olyan alak, amivel nem tud mit kezdeni.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345', 'currency' => 'HUF',
            'total' => '99999999999999999999', 'status' => 'FINISHED',
        ]],
    ])]);

    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf)))->toBeNull();
});

it('a LEVÁLASZTÁS is visz idempotencia-hivatkozást', function () {
    // Minden kimenő hívás visz egyet, a belső műveletből származtatva — és ez
    // az a hívás, ami akkor fut, amikor egy kártyát loptnak jelentettek.
    Http::fake([SIMPLEPAY_HOST.'/cardcancel' => simplepay_reply(['status' => 'FINISHED'])]);

    $this->gateway->detachPaymentMethod('card_token_1');

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"orderRef":"detach-'));
});

it('a MIT terhelés a tárolt tokent viszi, és nem irányít sehova', function () {
    // A megújítás útja: nincs vevő a képernyő előtt, tehát nincs fizetőoldal
    // sem — az elküldött válasz maga a kimenet.
    Http::fake([SIMPLEPAY_HOST.'/dorecurring' => simplepay_reply([
        'transactionId' => '9912400',
        'orderRef' => 'vp-2',
        'status' => 'FINISHED',
        'finishDate' => '2026-05-01T10:00:00+02:00',
    ])]);

    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        paymentMethodToken: 'card_token_1',
        mandateReference: 'mandate_1',
        idempotencyKey: 'vp-2',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->requiresActionUrl)->toBeNull()
        ->and($result->settledAt?->toIso8601String())->toBe('2026-05-01T08:00:00+00:00');

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"token":"card_token_1"'));
});

it('a CSALÁSNAK jelölt fizetés hibakódot is visz, nem csak állapotot', function () {
    // A `payments.md`: `fraudulent` esetén nulla retry ÉS a fizetési mód
    // azonnal leválasztva. A hívó ezt csak akkor tudja megtenni, ha az OKOT is
    // megkapja, nem csak azt, hogy „nem sikerült".
    Http::fake([SIMPLEPAY_HOST.'/dorecurring' => simplepay_reply([
        'transactionId' => '9912401',
        'status' => 'FRAUD',
    ])]);

    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        paymentMethodToken: 'card_token_1',
        mandateReference: 'mandate_1',
        idempotencyKey: 'vp-3',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Failed)
        ->and($result->failureCode)->toBe('fraudulent');
});

it('a LEVÁLASZTÁS a szolgáltatónál is megtörténik, nem csak nálunk', function () {
    // Egy token, amit csak a mi táblánkból veszünk ki, a következő
    // megújításnál újra próbálkozik — ugyanaz a lopott kártya, egy hónappal
    // később.
    Http::fake([SIMPLEPAY_HOST.'/cardcancel' => simplepay_reply(['status' => 'FINISHED'])]);

    $this->gateway->detachPaymentMethod('card_token_1');

    Http::assertSent(fn ($request): bool => str_contains($request->body(), '"cardId":"card_token_1"'));
});

it('a VISSZATÉRÍTÉST a szolgáltatónál is meg tudja keresni', function () {
    // Specifikáció 12.5: időtúllépés után nincs szolgáltatói hivatkozásunk,
    // csak a sajátunk — és a create végpont újrahívása nem kérdés, hanem egy
    // második visszatérítés, amint a szolgáltató kulcsa lejár.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => 're_1',
            'orderRef' => 'ref-1',
            'currency' => 'HUF',
            'refundTotal' => '10000',
            'status' => 'FINISHED',
        ]],
    ])]);

    expect($this->gateway->findRefund('vp-1', 'ref-1', Money::of(10_000, $this->huf))?->reference)
        ->toBe('re_1');
});

it('MÁS ÖSSZEGŰ visszatérítésről nem állítja, hogy a miénk', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => 're_1',
            'currency' => 'HUF',
            'refundTotal' => '5000',
            'status' => 'FINISHED',
        ]],
    ])]);

    // Bizonyíték helyett semmi. Egy „igen" itt egy második visszatérítés.
    expect($this->gateway->findRefund('vp-1', 'ref-1', Money::of(10_000, $this->huf)))->toBeNull();
});

it('ISMERETLEN tranzakcióra nem talál ki választ', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply(['transactions' => []])]);

    expect($this->gateway->findPaymentIntent('9912999', Money::of(31_000, $this->huf)))->toBeNull();
});

it('NÉVTELEN választ nem fogad el tranzakciónak', function () {
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply(['paymentUrl' => SIMPLEPAY_HOST.'/pay/1'])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    )))->toThrow(GatewayCallFailed::class, 'named none');
});

it('a NEM OLVASHATÓ választ nem nevezi bukásnak', function () {
    // Egy válasz, amit nem tudunk elolvasni, NEM egy elutasított kérés: a
    // terhelés simán megtörténhetett. A különbség az, hogy az újrapróbálás
    // segít-e — és a rossz irányba tévedve dupla terhelés lesz belőle.
    $raw = 'ez nem json';

    Http::fake([SIMPLEPAY_HOST.'/start' => Http::response($raw, 200, [
        'Signature' => base64_encode(hash_hmac('sha384', $raw, SIMPLEPAY_SECRET, true)),
    ])]);

    try {
        $this->gateway->createPaymentIntent(new PaymentIntentRequest(
            amount: Money::of(31_000, $this->huf),
            customerReference: 'cus_1',
            idempotencyKey: 'vp-1',
        ));

        $this->fail('A hívásnak el kellett volna szállnia.');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable);
    }
});

it('HIBAKÓD NÉLKÜLI 500-at sem nevez bukásnak', function () {
    $raw = (string) json_encode(['valami' => 'mas']);

    Http::fake([SIMPLEPAY_HOST.'/start' => Http::response($raw, 500, [
        'Signature' => base64_encode(hash_hmac('sha384', $raw, SIMPLEPAY_SECRET, true)),
    ])]);

    try {
        $this->gateway->createPaymentIntent(new PaymentIntentRequest(
            amount: Money::of(31_000, $this->huf),
            customerReference: 'cus_1',
            idempotencyKey: 'vp-1',
        ));

        $this->fail('A hívásnak el kellett volna szállnia.');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable);
    }
});

it('TITOK vagy KERESKEDŐ nélkül el sem indul', function () {
    config()->set('ventpay.payments.simplepay.secret', '');

    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(RuntimeException::class, 'No SimplePay secret is configured');

    config()->set('ventpay.payments.simplepay.secret', SIMPLEPAY_SECRET);
    config()->set('ventpay.payments.simplepay.merchant', '');

    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(RuntimeException::class, 'No SimplePay merchant id');
});

it('NEM HTTPS végpontra nem küld fizetési kérést', function () {
    // Egy fizetési kérés sima HTTP-n mindenki kártyaadata, aki követi a
    // visszakapott linket.
    // A hoszt marad sandbox, hogy a fiók-kapu előbb ne szóljon közbe: itt a
    // SÉMA a tárgy. (Hogy az élesség a hosztnévből következik, önmagában is
    // gyenge pont — a `credentialIsLive()` kommentje kimondja.)
    config()->set('ventpay.payments.simplepay.endpoint', 'http://sandbox.simplepay.hu/payment/v2');

    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(RuntimeException::class, 'is not https');
});

it('a JSON payload csak OBJEKTUM lehet', function () {
    expect(fn () => $this->gateway->parseEvent('"csak egy szoveg"'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->gateway->parseEvent('{ nem json'))
        ->toThrow(InvalidArgumentException::class, 'not readable JSON');
});

it('a SIKERES visszatérítést a kért összeggel adja vissza', function () {
    Http::fake([SIMPLEPAY_HOST.'/refund' => simplepay_reply([
        'transactionId' => 're_1',
        'currency' => 'HUF',
        'refundTotal' => '10000',
        'status' => 'FINISHED',
        'finishDate' => '2026-05-02T09:00:00+02:00',
    ])]);

    $result = $this->gateway->refund(new RefundRequest(
        paymentReference: 'vp-1',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'ref-1',
    ));

    expect($result->reference)->toBe('re_1')
        ->and($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->amount->amountMinor)->toBe(10_000);
});

it('a VISSZATÉRÍTÉS keresése az ÖSSZEG hiányában sem talál ki választ', function () {
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [['transactionId' => 're_1', 'status' => 'FINISHED']],
    ])]);

    expect($this->gateway->findRefund('vp-1', 'ref-1', Money::of(10_000, $this->huf)))->toBeNull();
});

it('a WEBHOOK ellenőrzését az adapteren át is el lehet érni', function () {
    $body = (string) json_encode(['transactionId' => '9912345', 'status' => 'FINISHED']);

    expect($this->gateway->verifyWebhook($body, [
        'Signature' => base64_encode(hash_hmac('sha384', $body, SIMPLEPAY_SECRET, true)),
    ])->eventIdOrFail())->toBe('9912345');
});

it('a KAPCSOLAT elvesztését sem nevezi bukásnak', function () {
    // A legdrágább tévedés ebben az osztályban: egy hívás, ami sosem ért célba
    // VAGY sosem jött vissza, nem egy elutasított kérés. A terhelés
    // megtörténhetett.
    Http::fake(fn () => throw new ConnectionException('timed out'));

    try {
        $this->gateway->detachPaymentMethod('card_1');

        $this->fail('A hívásnak el kellett volna szállnia.');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable);
    }
});

it('a NEM OBJEKTUM választ sem fogadja el', function () {
    $raw = '"csak egy szoveg"';

    Http::fake([SIMPLEPAY_HOST.'/cardcancel' => Http::response($raw, 200, [
        'Signature' => base64_encode(hash_hmac('sha384', $raw, SIMPLEPAY_SECRET, true)),
    ])]);

    expect(fn () => $this->gateway->detachPaymentMethod('card_1'))
        ->toThrow(GatewayCallFailed::class, 'not an object');
});

it('a LEVÁLASZTÁS kulcsa a TOKENBŐL származik, nem véletlenszám', function () {
    // `payments.md`: „idempotencia-kulcsot visz, ami a belső művelet
    // azonosítójából származik. Véletlenszám tilos." A korábbi teszt csak a
    // `detach-` előtagot nézte, tehát egy `random_bytes`-ra cserélt levezetés
    // zölden átment volna.
    Http::fake([SIMPLEPAY_HOST.'/cardcancel' => simplepay_reply(['status' => 'FINISHED'])]);

    $sent = [];

    $this->gateway->detachPaymentMethod('card_token_1');
    $this->gateway->detachPaymentMethod('card_token_1');
    $this->gateway->detachPaymentMethod('card_token_2');

    Http::assertSent(function ($request) use (&$sent): bool {
        /** @var array<string, mixed> $body */
        $body = json_decode($request->body(), true);
        $sent[] = (string) ($body['orderRef'] ?? '');

        return true;
    });

    // És a nyers token nem utazik vissza a kulcsban: a levezetés átlátszatlan.
    expect($sent[0])->not->toContain('card_token_1')
        ->and($sent[2])->not->toContain('card_token_2');

    expect($sent)->toHaveCount(3)
        // Ugyanaz a token, ugyanaz a kulcs — kétszer leválasztva a szolgáltató
        // ugyanazt a műveletet látja.
        ->and($sent[0])->toBe($sent[1])
        // Más token, más kulcs.
        ->and($sent[2])->not->toBe($sent[0]);
});

it('a VEZETŐ NULLÁKKAL érkező összeget nem utasítja el', function () {
    // Egyes szolgáltatók nullára párnáznak. A korábbi hosszkorlát ezt
    // elutasította — és egy hamis elutasítás itt nem ártalmatlan: `null` lesz
    // belőle, abból „a szolgáltató nem mondta meg", abból pedig egy kifizetett,
    // mégis kiegyenlítetlen bizonylat a behajtási létrán.
    Http::fake([SIMPLEPAY_HOST.'/query' => simplepay_reply([
        'transactions' => [[
            'transactionId' => '9912345', 'currency' => 'HUF',
            'total' => '0000000000000000000031000', 'status' => 'FINISHED',
        ]],
    ])]);

    expect($this->gateway->findPaymentIntent('9912345', Money::of(31_000, $this->huf))?->status)
        ->toBe(PaymentIntentStatus::Succeeded);
});

it('a SZOLGÁLTATÓ saját azonosítója nélkül nem ad hivatkozást', function () {
    // Az `orderRef` tartalék a mi nevünket tette volna a mag által tárolt
    // gateway-hivatkozásba — és onnan ugyanaz a névtérkeveredés következik,
    // ami egy teljes kört elvitt.
    Http::fake([SIMPLEPAY_HOST.'/start' => simplepay_reply([
        'orderRef' => 'vp-1',
        'paymentUrl' => SIMPLEPAY_HOST.'/pay/1',
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_1',
        idempotencyKey: 'vp-1',
    )))->toThrow(GatewayCallFailed::class, 'named none');
});

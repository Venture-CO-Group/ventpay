<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

function stripe_fixture(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    return $decoded;
}

function stripe_account(bool $livemode = false): void
{
    // A KÖTÖTT bérlőé, nem a fixtúráé: az RLS a session változóját nézi, és
    // egy másik bérlő azonosítójával az insert jogosan bukik el.
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => app(TenantContext::class)->id(),
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => $livemode,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    // Felismert alakú teszt-kulcs. Az adapter nem „csak az élest nézi": ismert
    // előtagot KÖVETEL (`sk_`/`rk_`, `_live_`/`_test_`), és bármi másra nem
    // hív — ezért nem lehet itt egy tetszőleges sztring. Két literálból fűzve,
    // hogy a titok-szkennerek ne hitelesítőnek olvassák: fixtúra, nem kulcs.
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.stripe.webhook_secret', 'ventpay-test-webhook-signing-value');

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
    $this->gateway = app(StripeGateway::class);

    // A bérlő fiókja nyilvántartva — enélkül az adapter nem hív, és minden
    // teszt arról szólna.
    stripe_account();
});

it('a képességeit kimondja, és a nem deklaráltat elutasítja', function () {
    $capabilities = $this->gateway->capabilities();

    expect($capabilities->supports('recurring'))->toBeTrue()
        ->and($capabilities->supports('mit'))->toBeTrue()
        ->and($capabilities->supports('three_ds'))->toBeTrue()
        ->and($capabilities->supports('partial_refund'))->toBeTrue();

    // A kiegyenlítési riport BE VAN kötve — a `balanceTransactions()` lapoz,
    // kibontja a forrásobjektumot, és az egész rekonciliáció ezen fut. A lista
    // korábban tagadta, és a teszt korábbi alakja ezt a tagadást rögzítette:
    // egy képesség, amit az adapter tud, de a deklarációja letagad. Azért
    // tudott ennyire elcsúszni, mert a listát ÉLES KÓDBAN soha senki nem
    // olvasta — a `capabilities()`-t minden adapter deklarálta és senki nem
    // kérdezte meg.
    expect($capabilities->supports('payout_reporting'))->toBeTrue();

    // Amit a Stripe tud, de mi tényleg nem kötöttünk be: a kimondott nem jobb,
    // mint a hallgatólagos igen.
    expect(fn () => $capabilities->require('delayed_capture'))
        ->toThrow(UnsupportedCapability::class);
});

it('a forintot századokban küldi ki, és a válasz forintban jön vissza', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response(stripe_fixture('payment_intent_succeeded')),
    ]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-1',
        paymentMethodToken: 'pm_probe',
    ));

    Http::assertSent(function (Request $request): bool {
        return $request['amount'] === 3_100_000 && $request['currency'] === 'huf';
    });

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->amount->amountMinor)->toBe(31_000)
        ->and($result->amount->currency->code)->toBe('HUF');
});

it('az idempotencia-kulcs a BELSŐ műveletből származik, és kétszer ugyanaz', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded')),
    ]);

    $request = new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'invoice-2026-03',
    );

    $this->gateway->createPaymentIntent($request);
    $this->gateway->createPaymentIntent($request);

    $keys = [];

    Http::assertSent(function (Request $request) use (&$keys): bool {
        $keys[] = $request->header('Idempotency-Key')[0] ?? null;

        return true;
    });

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1])
        ->and($keys[0])->not->toBeNull();
});

it('két tenant ugyanazzal a belső kulccsal külön idempotencia-kulcsot küld', function () {
    // Az idempotencia-kulcs csak tenanten belül egyedi (a tároló indexe
    // `(tenant_id, idempotency_key, endpoint)`). Tenant nélkül két bérlő
    // ugyanazt a kulcsot küldené, és a Stripe a MÁSIK bérlő fizetését adná
    // vissza válaszként.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    $request = new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'invoice-2026-03',
    );

    $this->gateway->createPaymentIntent($request);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);
    $this->context->bind($beta->id, Mode::Test);
    stripe_account();

    app(StripeGateway::class)->createPaymentIntent($request);

    $keys = [];
    Http::assertSent(function (Request $request) use (&$keys): bool {
        $keys[] = $request->header('Idempotency-Key')[0] ?? null;

        return true;
    });

    expect($keys[0])->not->toBe($keys[1]);
});

it('a 3DS-t igénylő fizetésre átirányítási adatot ad, nem hibát', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_requires_action'))]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-3ds',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::RequiresAction)
        ->and($result->requiresActionUrl)->toStartWith('https://hooks.stripe.com/')
        ->and($result->clientSecret)->not->toBeNull();
});

it('az elutasított kártyát belső hibakódra képezi, nem a Stripe szövegére', function () {
    Http::fake([
        'api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_card_declined'), 402),
    ]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-declined',
    ));

    // A KÍSÉRLET bukott el, a szándék nem: a `requires_payment_method` azt
    // jelenti, hogy a vevő másik kártyát adhat. „Failed"-nek olvasva eldobnánk
    // egy még befejezhető fizetést. A kudarcot a hibakód mondja ki, nem az
    // állapot — a kettő két külön kérdés.
    expect($result->status)->toBe(PaymentIntentStatus::RequiresPaymentMethod)
        ->and($result->failureCode)->toBe(GatewayFailure::InsufficientFunds->value)
        ->and($result->reference)->toBe(stripe_fixture('payment_intent_card_declined')['error']['payment_intent']['id']);
});

it('a szándék nélküli hiba viszont bukott fizetés, nem félig kész', function () {
    // Ha a Stripe hibát ad és nincs mellette payment_intent (rate limit,
    // hibás kérés), nincs mit folytatni.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('rate_limited'), 429)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-rate-limited',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Failed)
        ->and($result->failureCode)->toBe(GatewayFailure::TemporarilyUnavailable->value)
        ->and($result->reference)->toBe('');
});

it('MIT megújításkor off_session-t küld, a mandátumra hivatkozva', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        paymentMethodToken: 'pm_probe',
        mandateReference: 'mandate-1',
        idempotencyKey: 'renewal-2026-04',
    ));

    Http::assertSent(function (Request $request): bool {
        return $request['off_session'] === 'true'
            && $request['confirm'] === 'true'
            && $request['payment_method'] === 'pm_probe';
    });
});

it('a MIT-en kért hitelesítést NEM próbálja újra némán', function () {
    // Specifikáció 12.3. A visszaadott hibakód kimondja, hogy a vevő kell
    // hozzá, és hogy nem újrapróbálható — a dunning ezt olvassa.
    Http::fake([
        'api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_authentication_required'), 402),
    ]);

    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        paymentMethodToken: 'pm_probe',
        mandateReference: 'mandate-1',
        idempotencyKey: 'renewal-2026-05',
    ));

    $failure = GatewayFailure::from((string) $result->failureCode);

    expect($failure)->toBe(GatewayFailure::AuthenticationRequired)
        ->and($failure->isRetryable())->toBeFalse()
        ->and($failure->needsCustomer())->toBeTrue();

    // És egyetlen hívás ment ki, nem kettő.
    Http::assertSentCount(1);
});

it('a részleges visszatérítés összege forintban megy és forintban jön', function () {
    Http::fake(['api.stripe.com/v1/refunds' => Http::response(stripe_fixture('refund_succeeded'))]);

    $result = $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_3Oq1aB2eZvKYlo2C0abcdefg',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-1',
    ));

    Http::assertSent(fn (Request $request): bool => $request['amount'] === 1_000_000);

    expect($result->amount->amountMinor)->toBe(10_000)
        ->and($result->status)->toBe(PaymentIntentStatus::Succeeded);
});

it('a fizetési mód leválasztása a Stripe végpontjára megy', function () {
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pm_probe', 'object' => 'payment_method'])]);

    $this->gateway->detachPaymentMethod('pm_probe');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/payment_methods/pm_probe/detach'));
});

it('a setup intent kliens-titkot ad', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('setup_intent_succeeded'))]);

    $result = $this->gateway->createSetupIntent(new SetupIntentRequest(
        customerReference: 'cus_probe',
        idempotencyKey: 'setup-1',
    ));

    expect($result->clientSecret)->not->toBeNull()
        ->and($result->status)->toBe(PaymentIntentStatus::Succeeded);
});

it('a kapcsoló nélkül, élő kulccsal fel sem épül (teszt kulccsal teszt módban igen: StripeTestModeTest)', function () {
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.secret', 'sk_live_abc');

    expect(fn () => app(GatewayFactory::class)->make('stripe'))
        ->toThrow(LiveDriverDisabled::class);
});

it('kapcsolóval viszont a Stripe adaptert adja', function () {
    config()->set('ventpay.live.payments', true);

    expect(app(GatewayFactory::class)->make('stripe'))->toBeInstanceOf(StripeGateway::class);
});

it('az olvashatatlan 502 kimenetele ISMERETLEN, nem bukott', function () {
    // A dunning `GatewayFailure`-t olvas; kivételt nem tud olvasni — ezért nem
    // kivétel. De `failed` sem: egy edge 502 után a terhelés simán lemehetett
    // a szolgáltatónál, és bukottnak olvasva a bizonylat újra szabaddá válik.
    // A vevő ekkor kétszer fizet ugyanazért a számláért.
    Http::fake(['api.stripe.com/*' => Http::response('<html>502 Bad Gateway</html>', 502)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-502',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Unknown)
        ->and($result->status->isKnown())->toBeFalse()
        ->and($result->status->isFinal())->toBeFalse()
        ->and($result->failureCode)->toBe(GatewayFailure::TemporarilyUnavailable->value);
});

it('a Stripe SAJÁT 429-e viszont bukott kérés — az nem ment át', function () {
    // A különbség nem a státuszkódban van, hanem abban, hogy megértettük-e a
    // választ. Ha a Stripe a saját JSON-jával utasít el, semmit nem terhelt.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('rate_limited'), 429)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-429-json',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Failed)
        ->and($result->status->isKnown())->toBeTrue()
        ->and(GatewayFailure::from((string) $result->failureCode)->isRetryable())->toBeTrue();
});

it('az üres 200-as törzs sem kivétel', function () {
    Http::fake(['api.stripe.com/*' => Http::response('', 200)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-empty',
    ));

    expect($result->failureCode)->toBe(GatewayFailure::TemporarilyUnavailable->value);
});

it('a visszatérítés összegét nem veszi el a szolgáltatótól ellenőrzés nélkül', function () {
    // A payments szabály: a visszatérítés soha nem haladhatja meg a fizetést.
    // Ez az egyetlen réteg, ami a kértet és a kapottat EGYSZERRE látja.
    Http::fake(['api.stripe.com/v1/refunds' => Http::response([
        'id' => 're_probe', 'object' => 'refund', 'status' => 'succeeded',
        'amount' => 9_900_000, 'currency' => 'huf',
    ])]);

    expect(fn () => $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-mismatch',
    )))->toThrow(GatewayContradiction::class);
});

it('a válasz devizáját sem — 31 000 Ft nem lehet 31 000 EUR', function () {
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_probe', 'object' => 'payment_intent', 'status' => 'succeeded',
        'amount' => 3_100_000, 'currency' => 'eur',
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-currency',
    )))->toThrow(GatewayContradiction::class);
});

it('az összeg nélküli sikeres válasz sem könyveli el a kért összeget rendezettként', function () {
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_probe', 'object' => 'payment_intent', 'status' => 'succeeded',
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-no-amount',
    )))->toThrow(GatewayContradiction::class);
});

it('ugyanaz a belső kulcs két végponton KÜLÖN kimenő kulcsot kap', function () {
    // A belső egyediség `(tenant_id, idempotency_key, endpoint)`, tehát a hívó
    // JOGOSAN használja ugyanazt a kulcsot két végponton. Kifelé azonosan
    // küldve a Stripe `idempotency_error`-t ad → `RequestRejected` → nem
    // újrapróbálható → a visszatérítés némán soha nem történik meg.
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response(stripe_fixture('payment_intent_succeeded')),
        'api.stripe.com/v1/refunds' => Http::response(stripe_fixture('refund_succeeded')),
    ]);

    $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'invoice-2026-03',
    ));

    $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_3Oq1aB2eZvKYlo2C0abcdefg',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'invoice-2026-03',
    ));

    $keys = [];
    Http::assertSent(function (Request $request) use (&$keys): bool {
        $keys[$request->url()] = $request->header('Idempotency-Key')[0] ?? null;

        return true;
    });

    expect(array_values($keys))->toHaveCount(2)
        ->and(array_values($keys)[0])->not->toBe(array_values($keys)[1]);
});

it('a fizetési mód azonosítóját megvizsgálja, mielőtt útvonalba teszi', function () {
    // A `pm_...` token a Stripe.js folyamatban a kliens felől érkezik. Útvonalba
    // illesztve egy `../` a kérést egy MÁSIK végpontra viszi — az RFC 3986
    // feloldás után `/v1/charges/ch_x/detach` lesz belőle.
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pm_probe'])]);

    expect(fn () => $this->gateway->detachPaymentMethod('pm_x/../../charges/ch_v'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->gateway->detachPaymentMethod('pm_x?expand[]=customer'))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('a csalárdnak jelölt kártyát azonnal leválasztandónak mondja', function () {
    // A payments szabály: `stolen_card` / `fraudulent` esetén nulla retry ÉS a
    // fizetési mód azonnal leválasztva. A nulla retry önmagában kevés — az
    // adapter kimenetének hordoznia kell a leválasztási döntést is.
    Http::fake(['api.stripe.com/*' => Http::response([
        'error' => [
            'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'fraudulent',
            'payment_intent' => ['id' => 'pi_probe', 'status' => 'requires_payment_method'],
        ],
    ], 402)]);

    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-fraud',
    ));

    $failure = GatewayFailure::from((string) $result->failureCode);

    expect($failure)->toBe(GatewayFailure::Fraudulent)
        ->and($failure->isRetryable())->toBeFalse()
        ->and($failure->mustDetach())->toBeTrue();

    // És a lopott kártya ugyanígy.
    expect(GatewayFailure::CardStolen->mustDetach())->toBeTrue()
        ->and(GatewayFailure::InsufficientFunds->mustDetach())->toBeFalse();
});

it('a nem regisztrált devizát a hívás ELŐTT utasítja el', function () {
    // A `capabilities()` `multi_currency`-t hirdet, a regiszterben hat deviza
    // van. Ha az ismeretlen deviza csak a válasz feldolgozásakor bukik el, a
    // terhelés már lement — a hibát egy sikeres fizetés után kapjuk.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(1_000, new Currency('SEK', 2)),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-sek',
    )))->toThrow(UnknownCurrency::class);

    Http::assertNothingSent();
});

it('fiók-nyilvántartás nélkül egyetlen hívás sem indul', function () {
    DB::table('gateway_accounts')->delete();

    // A `gateway_accounts` azért létezik, hogy egy teszt kulcs éles fiókon
    // megtalálható legyen. Ha az ellenőrzés nincs bekötve, az az esemény, amit
    // őriz, a `PAYMENTS_LIVE` billentésekor következik be — ami
    // konfigurációváltozás, nem kódreview, tehát soha nem kerül emberi szem elé.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-no-account',
    )))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('éles fiók + teszt kulcs: a hívás előtt bukik el', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    DB::table('gateway_accounts')->delete();
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_live',
        'livemode' => true,
        'credential_source' => 'env',
        'display_name' => 'Alpha éles',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-live-account',
    )))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('a kimenő idempotencia-kulcs alakja befagyasztva', function () {
    // Ha ez az alak megváltozik, egy félbemaradt hívás újrapróbálása MÁS
    // kulcsot küld ki, a Stripe nem deduplikál, és a terhelés kétszer megy le.
    // A vektor a `tenant:endpoint:key` hármas sha256-ja — külön kiszámolva,
    // nem a kód kifejezésével.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'invoice-2026-03',
    ));

    $expected = 'ventpay_'.hash('sha256', $this->tenant->id.':payment_intent:invoice-2026-03');

    Http::assertSent(fn (Request $request): bool => ($request->header('Idempotency-Key')[0] ?? null) === $expected);
});

it('a függőben lévő visszatérítést nem kivétellel fogadja', function () {
    // A Stripe refund objektum saját állapotgépe `pending`-gel indul. A
    // fizetési szándék enumjához mérve ez „ismeretlen státusz" volt: a pénz
    // elment, a `re_…` azonosítót nem rögzítettük, a hívó kivételt kapott.
    Http::fake(['api.stripe.com/v1/refunds' => Http::response([
        'id' => 're_pending', 'object' => 'refund', 'status' => 'pending',
        'amount' => 1_000_000, 'currency' => 'huf',
    ])]);

    $result = $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-pending',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Processing)
        ->and($result->reference)->toBe('re_pending');
});

it('a leválasztás hibáját nem nyeli el', function () {
    // A `mustDetach()` azt ígéri, hogy a lopott kártya tokenje azonnal lekerül.
    // Egy 500 után bent marad, és ha a hívó sikernek látja, senki nem tud róla:
    // a következő megújítás újra megpróbálja — az a retry, amit a szabály tilt.
    Http::fake(['api.stripe.com/*' => Http::response(['error' => [
        'type' => 'api_error', 'code' => 'api_error',
    ]], 500)]);

    expect(fn () => $this->gateway->detachPaymentMethod('pm_probe'))
        ->toThrow(GatewayCallFailed::class);
});

it('a Stripe saját teszt-tokenjeit elfogadja', function () {
    // `pm_card_visa` és társai a sandbox kanonikus tokenjei. Ha a szabály
    // ezeket kizárja, pont akkor áll bele, amikor valaki éles sandboxból
    // rögzíti újra a fixture-öket (#21).
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pm_card_visa'])]);

    $this->gateway->detachPaymentMethod('pm_card_visa');

    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/pm_card_visa/detach'));
});

it('az olvashatatlan 429 és 408 átmeneti, nem a mi hibás kérésünk', function () {
    // Egy edge throttling vagy timeout nem a kérésünk hibája. Véglegesnek
    // olvasva az a megújítás, amit a dunning soha nem szed be.
    foreach ([408, 429] as $status) {
        Http::fake(['api.stripe.com/*' => Http::response('<html>too many</html>', $status)]);

        $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
            amount: Money::of(31_000, $this->huf),
            customerReference: 'cus_probe',
            idempotencyKey: 'op-'.$status,
        ));

        expect(GatewayFailure::from((string) $result->failureCode)->isRetryable())
            ->toBeTrue("HTTP {$status}: véglegesnek olvasva elmaradt bevétel");
    }
});

it('az eseményt a szolgáltató saját óráján olvassa, nem a miénken', function () {
    // A sorrendezés a szolgáltató időbélyegéből dől el (spec 12.5). A saját
    // óránkat olvasva minden újrajátszás újabbnak látszana mindennél, ami
    // előtte történt — és a régebbi objektum felülírná az újabbat.
    $event = $this->gateway->parseEvent((string) json_encode([
        'id' => 'evt_probe',
        'type' => 'payment_intent.succeeded',
        'created' => 1_789_128_000,
        'data' => ['object' => ['id' => 'pi_probe']],
    ]));

    expect($event->id)->toBe('evt_probe')
        ->and($event->type)->toBe('payment_intent.succeeded')
        ->and($event->objectReference)->toBe('pi_probe')
        ->and($event->occurredAt)->toBe('2026-09-11T12:00:00+00:00');
});

it('a hiányos eseményt elutasítja, nem tölti ki üresen', function () {
    // A webhook csak trigger (4. tiltás), de a triggerből ki kell derülnie,
    // MIRE kérdezünk vissza. Üres objektumhivatkozással a visszakérdezés egy
    // találomra választott objektumra menne.
    $cases = [
        'nincs id' => ['type' => 'x', 'data' => ['object' => ['id' => 'pi_1']]],
        'nincs type' => ['id' => 'evt_1', 'data' => ['object' => ['id' => 'pi_1']]],
        'nincs objektum' => ['id' => 'evt_1', 'type' => 'x'],
        'objektum id nélkül' => ['id' => 'evt_1', 'type' => 'x', 'data' => ['object' => []]],
    ];

    foreach ($cases as $label => $payload) {
        expect(fn () => $this->gateway->parseEvent((string) json_encode($payload)))
            ->toThrow(InvalidArgumentException::class, null, $label);
    }

    expect(fn () => $this->gateway->parseEvent('nem json'))->toThrow(InvalidArgumentException::class);
});

it('a setup intent visszatérési címet is továbbít, ha kap', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('setup_intent_succeeded'))]);

    $this->gateway->createSetupIntent(new SetupIntentRequest(
        customerReference: 'cus_probe',
        idempotencyKey: 'setup-return',
        returnUrl: 'https://dev.ventpay.app/checkout/return',
    ));

    Http::assertSent(function (Request $request): bool {
        return $request['return_url'] === 'https://dev.ventpay.app/checkout/return'
            && $request['usage'] === 'off_session';
    });
});

it('a leírást továbbadja, de a fizetési mód nélküli szándékot nem erősíti meg', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-desc',
        description: '2026. márciusi előfizetés',
    ));

    Http::assertSent(function (Request $request): bool {
        return $request['description'] === '2026. márciusi előfizetés'
            && ! isset($request['confirm']);
    });
});

it('a visszatérítés indokát metaadatként viszi, nem a fő mezőkben', function () {
    Http::fake(['api.stripe.com/v1/refunds' => Http::response(stripe_fixture('refund_succeeded'))]);

    $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-reason',
        reason: 'duplicate_charge',
    ));

    Http::assertSent(fn (Request $request): bool => $request['metadata']['reason'] === 'duplicate_charge');
});

it('az éles előtagú kulcsot élesnek ismeri fel', function () {
    // A `mode()` ezt a betűt olvassa, és ezen áll az egész fiók-egyeztetés:
    // éles kulcs + teszt fiók, vagy fordítva. Ha az előtag felismerése
    // elromlik, az ellenőrzés csendben mindig ugyanazt mondja.
    config()->set('ventpay.payments.stripe.secret', 'sk_'.'live_placeholder');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    // A nyilvántartott fiók teszt-fiók, a kulcs éles: a hívás el sem indul.
    expect(fn () => app(StripeGateway::class)->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-live-key',
    )))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('titok nélkül nem indít hívást', function () {
    config()->set('ventpay.payments.stripe.secret', '');

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-no-secret',
    )))->toThrow(RuntimeException::class);
});

it('ismeretlen státuszra nem talál ki állapotot', function () {
    // Egy nem ismert státusz alapján állapotot választani annyi, mint a core
    // szabályait bizonyíték nélkül alkalmazni egy fizetésre.
    Http::fake(['api.stripe.com/*' => Http::response([
        'id' => 'pi_probe', 'object' => 'payment_intent', 'status' => 'valami_uj',
        'amount' => 3_100_000, 'currency' => 'huf',
    ])]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-unknown-status',
    )))->toThrow(InvalidArgumentException::class);
});

it('a státusz nélküli sikeres válasz sem megy át', function () {
    // Egy `Http::fake` térkép, nem kettő egymás után: a `Http::fake` hívások
    // összeadódnak, és az első illeszkedő minta nyer — egy `api.stripe.com/*`
    // után a később regisztrált pontosabb minta soha nem fut.
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_probe', 'object' => 'payment_intent', 'amount' => 3_100_000, 'currency' => 'huf',
        ]),
        'api.stripe.com/v1/refunds' => Http::response([
            'id' => 're_x', 'amount' => 1_000_000, 'currency' => 'huf',
        ]),
    ]);

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-no-status',
    )))->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-no-status',
    )))->toThrow(InvalidArgumentException::class);
});

it('a hibás visszatérítést hibás eredményként adja vissza, nem kivételként', function () {
    Http::fake(['api.stripe.com/v1/refunds' => Http::response([
        'error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded'],
    ], 400)]);

    $result = $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-already',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Failed)
        ->and($result->reference)->toBe('');
});

it('a korlátozott jogú éles kulcsot is élesnek ismeri fel', function () {
    // A Stripe `rk_live_` előtagja a korlátozott jogú kulcsé — és épp ez az,
    // amit a legkisebb jogosultság elve szerint egy fizetési integrációhoz
    // ajánlanak. Csak az `sk_live_`-t nézve egy `rk_live_` kulcs „teszt"-nek
    // olvasódik, és egy teszt fiókra nyilvántartott bérlő hívása ÉLES fiókon,
    // valódi pénzzel megy le.
    //
    // A repó saját titok-szkennere ezt már tudja: a mintája
    // `(sk|rk|pk)_live_`. Két ellentétes definíció az „éles kulcs"-ról egy
    // repóban addig ártalmatlan, amíg a szigorúbb az, amelyik a pénzt őrzi.
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'live_placeholder');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    expect(fn () => app(StripeGateway::class)->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-restricted-live',
    )))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('ismeretlen alakú kulccsal egyáltalán nem hív', function () {
    // Csonkolt kulcs, elgépelt env, másik szolgáltató kulcsa — mind „nem
    // sk_live_". Teszt felé nyitva olvasva mindegyik teszt kulcsnak látszik,
    // és az őr átengedi. A biztonságos irány a fordított: ismert alakot
    // követelünk, és ismeretlennél nem hívunk.
    config()->set('ventpay.payments.stripe.secret', 'valami_amit_nem_ismerunk');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    expect(fn () => app(StripeGateway::class)->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-unknown-key',
    )))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('a visszatérítés hibája is hordoz hibakódot, nem csak „sikertelen"-t', function () {
    // Egy 429 és egy `charge_already_refunded` ma egyformán `Failed` volt.
    // Az elsőt újra kell próbálni, a másodikat soha — és ha a hívó a
    // különbséget nem látja, vagy elakad egy visszatérítés, vagy kétszer fizet.
    // Sorozat, nem két `Http::fake`: a `fake` hívások összeadódnak, és az
    // első illeszkedő minta nyer — a második regisztráció soha nem futna.
    Http::fake(['api.stripe.com/v1/refunds' => Http::sequence()
        ->push('<html>throttled</html>', 429)
        ->push(['error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded']], 400),
    ]);

    $transient = $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-429',
    ));

    $final = $this->gateway->refund(new RefundRequest(
        paymentReference: 'pi_probe',
        amount: Money::of(10_000, $this->huf),
        idempotencyKey: 'refund-already-2',
    ));

    expect(GatewayFailure::from((string) $transient->failureCode)->isRetryable())->toBeTrue()
        ->and(GatewayFailure::from((string) $final->failureCode)->isRetryable())->toBeFalse();
});

it('a leválasztás kivétele hordozza a hibát, nem csak leírja', function () {
    // A `mustDetach()` úton az a kérdés, hogy egy átmeneti 500-at újra kell
    // próbálni, egy elutasított kérést pedig eszkalálni. Szövegre illesztéssel
    // ezt eldönteni nem eldöntés.
    Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'api_error']], 500)]);

    try {
        $this->gateway->detachPaymentMethod('pm_probe');
        expect()->fail('a leválasztásnak el kellett volna buknia');
    } catch (GatewayCallFailed $e) {
        expect($e->failure)->toBe(GatewayFailure::TemporarilyUnavailable)
            ->and($e->failure->isRetryable())->toBeTrue();
    }
});

it('a lemondás sem enged szemét hivatkozást az útvonalba', function () {
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pi_x', 'status' => 'canceled'])]);

    expect(fn () => $this->gateway->cancelPaymentIntent('pi_x/../../charges/ch_v', 'cancel:1'))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('az olvashatatlan lekérdezésből nem lesz bizonyíték', function () {
    // A visszakérdezés is elérhetetlen lehet. „Nincs ilyen visszatérítés"
    // választ adni rá olyan állítás, amire nincs alapunk — a hívó pedig
    // bizonyítéknak olvasná, hogy semmi nem történt.
    Http::fake(['api.stripe.com/*' => Http::response('<html>502</html>', 502)]);

    expect($this->gateway->findRefund('pi_probe', 'refund:1', Money::of(100, $this->huf)))->toBeNull();
});

it('a visszakérdezés GET-tel megy, és a kapott állapotot adja vissza', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
            array_replace(stripe_fixture('payment_intent_requires_action'), ['id' => 'pi_kerdes'])
        ),
    ]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
        && str_starts_with($request->url(), 'https://api.stripe.com/v1/payment_intents/pi_kerdes'));

    expect($result?->status)->toBe(PaymentIntentStatus::RequiresAction)
        ->and($result?->amount->amountMinor)->toBe(31_000);
});

it('a visszakérdezés a legutóbbi hibakódot is leképezve hozza', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response([
            'id' => 'pi_kerdes',
            'object' => 'payment_intent',
            'amount' => 3_100_000,
            'currency' => 'huf',
            'status' => 'requires_payment_method',
            'last_payment_error' => ['type' => 'card_error', 'code' => 'card_declined'],
        ]),
    ]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    // A saját kódunk, nem a Stripe-é: a dunning ebből dönt, és egy nyers
    // szolgáltatói sztring ott már szivárgás.
    expect($result?->failureCode)->toBe(GatewayFailure::Declined->value);
});

it('ha nem tudunk kérdezni, a visszakérdezés nem talál ki állapotot', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(stripe_fixture('rate_limited'), 429),
    ]);

    // Null, nem „failed". Egy sikertelen olvasásból kitalált bukás szabadon
    // engedi a bizonylatot, és a vevő másodszor is fizet.
    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf)))->toBeNull();
});

it('a nem leképezhető státuszra sem talál ki semmit', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response([
            'id' => 'pi_kerdes',
            'object' => 'payment_intent',
            'amount' => 3_100_000,
            'currency' => 'huf',
            'status' => 'valami_uj_allapot',
        ]),
    ]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf)))->toBeNull();
});

it('MÁS objektumról szóló válasz ellentmondás, nem eredmény', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
            array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_egy_masik'])
        ),
    ]);

    // Leírva a mi fizetésünket más pénzére állítaná át, és onnantól minden
    // további kérdés a rossz objektumot kérdezné.
    expect(fn () => $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf)))
        ->toThrow(GatewayContradiction::class);
});

it('a visszakérdezés is a kért összeghez tartja a választ', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response([
            'id' => 'pi_kerdes',
            'object' => 'payment_intent',
            'amount' => 9_900_000,
            'currency' => 'huf',
            'status' => 'succeeded',
        ]),
    ]);

    expect(fn () => $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf)))
        ->toThrow(GatewayContradiction::class);
});

it('a szabálytalan alakú hivatkozás nem kerül bele a kérés útvonalába', function () {
    Http::preventStrayRequests();

    expect(fn () => $this->gateway->findPaymentIntent('../refunds', Money::of(31_000, $this->huf)))
        ->toThrow(InvalidArgumentException::class);
});

/**
 * @param  array<string, mixed>  $source
 * @return array<string, mixed>
 */
function balance_page(array $source, string $type = 'charge', int $amount = 3_100_000): array
{
    return [
        'object' => 'list',
        'has_more' => false,
        'data' => [[
            'id' => 'txn_1',
            'object' => 'balance_transaction',
            'type' => $type,
            'amount' => $amount,
            'fee' => 90_000,
            'net' => $amount - 90_000,
            'currency' => 'huf',
            'created' => 1_772_409_600,
            'source' => $source,
        ]],
    ];
}

it('a szolgáltatói könyv lekérése egy devizára szól, és az ablakra', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']
    ))]);

    $this->gateway->balanceTransactions(
        Carbon::parse('2026-03-01T00:00:00Z'),
        Carbon::parse('2026-04-01T00:00:00Z'),
        'HUF',
    );

    // Deviza nélkül a hívó több elszámolási egyenleg minor unitjait adná össze,
    // ami nem szám.
    Http::assertSent(fn (Request $request): bool => $request['currency'] === 'huf'
        && $request['created']['gte'] === Carbon::parse('2026-03-01T00:00:00Z')->getTimestamp()
        && $request['created']['lt'] === Carbon::parse('2026-04-01T00:00:00Z')->getTimestamp());
});

it('a TERHELÉS a fizetési szándékra kulcsolódik', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->transactions[0]->sourceReference)->toBe('pi_1');
});

it('a VISSZATÉRÍTÉS a saját azonosítójára, nem a fizetésére', function () {
    // A szolgáltató a refund objektumra is ráteszi a `payment_intent`-et. Arra
    // kulcsolva minden visszatérítés KÉTSZER jelentene: a terhelés hiányzó
    // eseményként, a saját `re_…` sorunk pedig ismeretlen tranzakcióként.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 're_1', 'object' => 'refund', 'payment_intent' => 'pi_1'],
        type: 'refund',
        amount: -1_000_000,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->transactions[0]->sourceReference)->toBe('re_1')
        ->and($page->transactions[0]->type)->toBe(BalanceTransactionType::Refund)
        // Előjelesen: a szolgáltató könyvén a visszatérítés negatív, és ez a
        // jelentése, nem hiba.
        ->and($page->transactions[0]->gross->amountMinor)->toBe(-10_000);
});

it('a VITA szintén a sajátjára', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_1'],
        type: 'adjustment',
        amount: -3_100_000,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->transactions[0]->sourceReference)->toBe('dp_1')
        ->and($page->transactions[0]->type)->toBe(BalanceTransactionType::Dispute);
});

it('a MEGNYERT vita nem ugyanaz, mint az elvesztett', function () {
    // A szolgáltató mindkettőt `adjustment`-nek hívja; az előjel különbözteti
    // meg őket. Egy típusnak olvasva egy megnyert vita olyan fizetést keresne,
    // amit már egyszer leszámoltunk.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'dp_1', 'object' => 'dispute', 'payment_intent' => 'pi_1'],
        type: 'adjustment',
        amount: 3_100_000,
    ))]);

    expect($this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF')->transactions[0]->type)
        ->toBe(BalanceTransactionType::DisputeReversal);
});

it('a BUKOTT visszatérítés ellentétele a visszatérítésre mutat, visszajövetelként (HUMAN-QUEUE #37)', function () {
    // A `refund_failure` eddig a fel nem sorolt ágra ment (`Other`), és a
    // rekonciliáció kihagyta — a visszatérítés közben nálunk is eltűnt.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 're_1', 'object' => 'refund', 'payment_intent' => 'pi_1'],
        type: 'refund_failure',
        amount: 1_000_000,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->transactions[0]->sourceReference)->toBe('re_1')
        ->and($page->transactions[0]->type)->toBe(BalanceTransactionType::RefundReversal)
        ->and($page->transactions[0]->gross->amountMinor)->toBe(10_000);
});

it('a devizás terhelésnél a megjelenítési összeg is megvan', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1', 'currency' => 'huf', 'amount' => 3_100_000]
    ))]);

    $transaction = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF')->transactions[0];

    expect($transaction->presented?->amountMinor)->toBe(31_000)
        ->and($transaction->presented?->currency->code)->toBe('HUF');
});

it('az olvashatatlan sort NEVESÍTI, nem olvassa nullának és nem is dobja el a futást', function () {
    // Némán nullává téve a teljes összeg hamis eltérésként jelenne meg, a
    // hiányzó időbélyeg pedig 1970-be tenné a mozgást — rossz hónapba. Kivétellel
    // viszont EGY ismeretlen alakú sor az EGÉSZ platform rekonciliációját
    // megállítaná, minden bérlőét és minden devizáét, amíg valaki adapter-javítást
    // nem szállít — és közben senki hónapja nem zárható.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => false,
        'data' => [
            ['id' => 'txn_rossz', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'huf'],
            ['id' => 'txn_jo', 'object' => 'balance_transaction', 'type' => 'charge', 'amount' => 3_100_000,
                'fee' => 0, 'net' => 3_100_000, 'currency' => 'huf', 'created' => 1_772_409_600,
                'source' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']],
        ],
    ])]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->unreadable)->toBe(['txn_rossz'])
        // A többi sor feldolgozódik: egy ismeretlen alak nem veszi el a
        // hónapot a többiektől.
        ->and($page->transactions)->toHaveCount(1)
        ->and($page->transactions[0]->sourceReference)->toBe('pi_1');
});

it('a nem osztható HUF-díjú sor OLVASHATÓ marad — a kerekítés itt is a Stripe-határon történik (HUMAN-QUEUE #97 a, PR #103 review 1)', function () {
    // Korábban a `signedFromStripe()` a díjon dobott, és a kivétel a TELJES
    // sort olvashatatlanná tette — a bruttó összeget is, amit a rekonciliáció
    // ténylegesen összehasonlít (`DatabaseReconciliation::comparableAmount()`
    // csak a `presented`/`gross` mezőt nézi, a díjat soha). `feeFromStripe()`
    // itt is kerekít, nem dob.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => false,
        'data' => [
            ['id' => 'txn_1', 'object' => 'balance_transaction', 'type' => 'charge', 'amount' => 3_100_000,
                // 19 050 fillér = 190,50 Ft, nem osztható 100-zal.
                'fee' => 19_050, 'net' => 3_100_000 - 19_050, 'currency' => 'huf', 'created' => 1_772_409_600,
                'source' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']],
        ],
    ])]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF');

    expect($page->unreadable)->toBe([])
        ->and($page->transactions)->toHaveCount(1)
        ->and($page->transactions[0]->gross->amountMinor)->toBe(31_000)
        ->and($page->transactions[0]->fee->amountMinor)->toBe(191)
        ->and($page->transactions[0]->net->amountMinor)->toBe(31_000 - 191);
});

it('a lapozó kurzor a NYERS sorból jön, nem a feldolgozottból', function () {
    // Egy kihagyott sor különben kétszer lapozódna át, egy egészen kihagyott
    // oldal pedig csendben véget vetne a bejárásnak, miközben a szolgáltató
    // azt mondja, van még — részleges válasz, ami teljesnek látszik.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => true,
        'data' => [
            ['id' => 'txn_1', 'object' => 'balance_transaction', 'type' => 'charge', 'amount' => 100,
                'fee' => 0, 'net' => 100, 'currency' => 'huf', 'created' => 1_772_409_600,
                'source' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']],
            'nem tömb',
        ],
    ])]);

    expect($this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF')->nextCursor)->toBe('txn_1');
});

it('ha nem tudunk kérdezni, a könyv nem üres listaként jön vissza', function () {
    // Üres lapot adva a rekonciliáció minden rögzítésünket ismeretlen
    // tranzakciónak jelentené — egy kimaradásból így lesz több száz hamis tétel.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(stripe_fixture('rate_limited'), 429)]);

    expect(fn () => $this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF'))
        ->toThrow(GatewayCallFailed::class);
});

it('az olvashatatlan megjelenítési összeget elutasítja, nem elszámolásinak olvassa', function () {
    // Amióta a rekonciliáció ebből dönti el, MELYIK deviza futásába tartozik
    // egy mozgás, egy „nem tudtam elolvasni" null azt állítaná, hogy a vevőt
    // az elszámolási devizában terhelték — és pontosan azt a két hamis tételt
    // gyártaná, amit a mező megelőzni hivatott.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1', 'currency' => 'eur', 'amount' => 'sok']
    ))]);

    expect($this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF')->unreadable)
        ->toBe(['txn_1']);
});

it('a megjelenítési összeg hiánya viszont nem hiba — az a hétköznapi eset', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']
    ))]);

    expect($this->gateway->balanceTransactions(now()->subDay(), now(), 'HUF')->transactions[0]->presented)
        ->toBeNull();
});

it('a VISSZAKÉRDEZÉS a pénzmozgás pillanatát viszi, nem az intent létrehozását', function () {
    // A kettő a 3DS-kihívás két oldalán van, és akár két különböző hónapban.
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1',
            'object' => 'charge',
            'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500],
        ]])
    )]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    // A balance transaction: pontosan az a mező, amire a rekonciliáció ablakoz.
    expect($result?->settledAt?->getTimestamp())->toBe(1_772_500_500);
});

it('kibontott terhelés nélkül inkább semmit mond, mint az intent idejét', function () {
    // Egy magabiztosan kimondott rossz pillanat rosszabb, mint egy hiányzó,
    // amiről a hívó tudja, hogy visszaesett a saját órájára.
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes'])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->settledAt)
        ->toBeNull();
});

it('a visszakérdezés a szolgáltató díját is hozza, ugyanabból a kibontott tételből (HUMAN-QUEUE #96 c)', function () {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1',
            'object' => 'charge',
            'created' => 1_772_500_000,
            // A Stripe HUF-ot században kéri (StripeAmountMapper): 32 000
            // század = 320 Ft — az aranyminta 01-es forgatókönyvének pontosan
            // ez a `psp_fee.observed` díja.
            'balance_transaction' => [
                'id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 32_000, 'currency' => 'huf',
            ],
        ]])
    )]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    expect($result?->fee?->amountMinor)->toBe(320)
        ->and($result?->fee?->currency->code)->toBe('HUF');
});

it('eltérő díj-deviza esetén a díjat a SAJÁT devizájában jelenti, nem a fizetés devizájában (HUMAN-QUEUE #97 b, tulajdonosi döntés 2026-10-01)', function () {
    // EUR terhelés, a díj HUF egyenlegen — nincs FX-konverzió, a díj a saját
    // devizájában megy tovább, a ledger pedig ezt önálló, saját devizájú
    // tételként könyveli (lásd a 31-es aranymintát).
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), [
            'id' => 'pi_kerdes', 'amount' => 12_700, 'amount_received' => 12_700, 'currency' => 'eur',
            'latest_charge' => [
                'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
                // 15 000 fillér = 150 Ft — a Stripe HUF-ot században adja,
                // StripeAmountMapper (HUMAN-QUEUE #2/#21).
                'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 15_000, 'currency' => 'huf'],
            ],
        ])
    )]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(127_00, $this->eur));

    expect($result?->fee?->amountMinor)->toBe(150)
        ->and($result?->fee?->currency->code)->toBe('HUF');
});

it('kibontott terhelés nélkül nincs díj — nem tippel', function () {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes'])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->fee)
        ->toBeNull();
});

it('nulla díjat nem jelent — az nem ugyanaz, mint az ismeretlen', function () {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 0, 'currency' => 'huf'],
        ]])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->fee)
        ->toBeNull();
});

it('a nem osztható HUF-díjat félnél felfelé egész forintra kerekíti, a Stripe-határon (HUMAN-QUEUE #97 a, tulajdonosi döntés 2026-10-01)', function () {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            // 19 050 fillér = 190,50 Ft, nem osztható 100-zal — az EGYETLEN
            // kerekítés itt, a Stripe-határon történik: 191 Ft.
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 19_050, 'currency' => 'huf'],
        ]])
    )]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    expect($result)->not->toBeNull()
        ->and($result?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result?->amount->amountMinor)->toBe(31_000)
        ->and($result?->fee?->amountMinor)->toBe(191)
        ->and($result?->fee?->currency->code)->toBe('HUF');
});

it('a nullára kerekülő HUF-díjat nem jelenti — 49 fillér nulla forint, az nem díj (PR #103 review 2)', function (int $fillerek) {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => $fillerek, 'currency' => 'huf'],
        ]])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->fee)
        ->toBeNull();
})->with([
    '1 fillér' => [1],
    '49 fillér — a felső határ, ami még nullára esik' => [49],
]);

it('az 50 fillér már egy forintra kerekül — ez a legkisebb díj, amit jelent (PR #103 review 2)', function () {
    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 50, 'currency' => 'huf'],
        ]])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->fee?->amountMinor)
        ->toBe(1);
});

it('negatív díjat nem jelent — váratlan előjel, hangosan (PR #103 review 3)', function () {
    Log::spy();

    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => -1, 'currency' => 'huf'],
        ]])
    )]);

    expect($this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf))?->fee)
        ->toBeNull();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'fee')
            && ($context['payment_intent'] ?? null) === 'pi_kerdes'
            && ($context['reason'] ?? null) === 'unexpected_fee_sign')
        ->once();
});

it('az ismeretlen díz-deviza sem bukik a teljes visszakérdezéssel', function () {
    Log::spy();

    Http::fake(['api.stripe.com/v1/payment_intents/pi_kerdes*' => Http::response(
        array_replace(stripe_fixture('payment_intent_succeeded'), ['id' => 'pi_kerdes', 'latest_charge' => [
            'id' => 'ch_1', 'object' => 'charge', 'created' => 1_772_500_000,
            'balance_transaction' => ['id' => 'txn_1', 'created' => 1_772_500_500, 'fee' => 100, 'currency' => 'zzz'],
        ]])
    )]);

    $result = $this->gateway->findPaymentIntent('pi_kerdes', Money::of(31_000, $this->huf));

    expect($result)->not->toBeNull()
        ->and($result?->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result?->fee)->toBeNull();

    Log::shouldHaveReceived('error')->once();
});

it('a LÉTREHOZÓ kérés nem kap új paramétert — az idempotencia-kulcsok miatt', function () {
    // A szolgáltató az idempotens kérés paramétereit összeveti az eredetiével,
    // és eltérésre hibát ad. Egy telepítés előtt kiadott, utána újrapróbált
    // kulcs így `idempotency_error`-t kapna — amit ez az adapter NEM
    // újrapróbálhatóra képez —, tehát a fizetés véglegesen bukna, miközben az
    // első kérés jó eséllyel már terhelt. A kulcs verziózása a másik irányba
    // rontana: egy friss kulcs ÚJ kérés, vagyis második terhelés.
    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(stripe_fixture('payment_intent_succeeded'))]);

    $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(31_000, $this->huf),
        customerReference: 'cus_probe',
        idempotencyKey: 'op-1',
        paymentMethodToken: 'pm_probe',
    ));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && ! array_key_exists('expand', (array) $request->data()));
});

it('a vita visszakérdezése: amit nem tud elolvasni, arra null — nem kitalált állapot (HUMAN-QUEUE #28)', function (array $body) {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response($body)]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed'))->toBeNull();
})->with([
    'ismeretlen állapot' => [['id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'charge_refunded']],
    'fizetés nélkül' => [['id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'needs_response']],
    'összeg nélkül' => [['id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'currency' => 'huf', 'status' => 'needs_response']],
]);

it('a vita visszakérdezése: szolgáltatói hibára null', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response(['error' => ['type' => 'api_error', 'message' => 'x']], 500)]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed'))->toBeNull();
});

it('a vita visszakérdezése: MÁSIK objektumról szóló válasz ellentmondás', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response(['id' => 'dp_masik', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost'])]);

    expect(fn () => $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed'))->toThrow(GatewayContradiction::class);
});

it('a vita-hivatkozás útvonalba kerül, ezért csak dp_ alakú lehet', function () {
    Http::fake();

    expect(fn () => $this->gateway->findDispute('dp_1/../charges'))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('a vita pénzmozgásai: a legkorábbi elvitel és a legkorábbi visszaadás, a hibás tételek nélkül', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'won',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037700],
            ['amount' => -3_100_000, 'created' => 1775037660],
            ['amount' => 3_100_000, 'created' => 1777629660],
            'nem tétel',
            ['amount' => 'x', 'created' => 1],
        ],
    ])]);

    $found = $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed');

    expect($found?->withdrawnAt?->getTimestamp())->toBe(1775037660)
        ->and($found?->reinstatedAt?->getTimestamp())->toBe(1777629660)
        ->and($found?->amount->amountMinor)->toBe(31_000);
});

it('a vita díja a LEGKORÁBBI elvitel tételéről jön, ugyanarról, amiről a withdrawnAt (HUMAN-QUEUE #96 c)', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            // A KÉSŐBBI elvitel-tétel más díjjal — ha ez nyerne, a teszt
            // csendben átmenne rossz értékkel.
            ['amount' => -3_100_000, 'created' => 1775037700, 'fee' => 9_999_900, 'currency' => 'huf'],
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 600_000, 'currency' => 'huf'],
        ],
    ])]);

    $found = $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed');

    // Az aranyminta 07-es forgatókönyvének díja: 600 000 század = 6000 Ft.
    expect($found?->fee?->amountMinor)->toBe(6_000)
        ->and($found?->fee?->currency->code)->toBe('HUF');
});

it('eltérő díj-deviza esetén a vita díját a SAJÁT devizájában jelenti, nem a vita/fizetés devizájában (HUMAN-QUEUE #97 b, tulajdonosi döntés 2026-10-01)', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            // A vita maga HUF, a díj-tétel EUR — ilyen valójában nem fordul
            // elő egy rendes Stripe-válaszban, de a leképzésnek attól még
            // helyesen kell viselkednie, ha mégis: a díj a SAJÁT devizájában
            // könyvel, FX-konverzió nélkül.
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 100, 'currency' => 'eur'],
        ],
    ])]);

    $found = $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed');

    expect($found?->fee?->amountMinor)->toBe(100)
        ->and($found?->fee?->currency->code)->toBe('EUR');
});

it('elvitel-tétel (még) nincs a vitán — a díj ismeretlen, nem nulla', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'warning_needs_response',
        'balance_transactions' => [],
    ])]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed')?->fee)->toBeNull();
});

it('a nem osztható vita-díjat félnél felfelé egész forintra kerekíti, a Stripe-határon (HUMAN-QUEUE #97 a, tulajdonosi döntés 2026-10-01)', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 19_050, 'currency' => 'huf'],
        ],
    ])]);

    $found = $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed');

    expect($found)->not->toBeNull()
        ->and($found?->state)->toBe(DisputeState::Lost)
        ->and($found?->amount->amountMinor)->toBe(31_000)
        ->and($found?->fee?->amountMinor)->toBe(191)
        ->and($found?->fee?->currency->code)->toBe('HUF');
});

it('a nullára kerekülő vita-díjat nem jelenti — 49 fillér nulla forint (PR #103 review 2)', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 49, 'currency' => 'huf'],
        ],
    ])]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed')?->fee)->toBeNull();
});

it('az 50 fillér vita-díj már egy forintra kerekül (PR #103 review 2)', function () {
    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 50, 'currency' => 'huf'],
        ],
    ])]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed')?->fee?->amountMinor)->toBe(1);
});

it('negatív vita-díjat nem jelent — váratlan előjel, hangosan (PR #103 review 3)', function () {
    Log::spy();

    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => -1, 'currency' => 'huf'],
        ],
    ])]);

    expect($this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed')?->fee)->toBeNull();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'fee')
            && ($context['dispute'] ?? null) === 'dp_1Oq1aB2eZvKYlo2Cdisputed'
            && ($context['reason'] ?? null) === 'unexpected_fee_sign')
        ->once();
});

it('a vita ismeretlen díj-devizája sem bukik a teljes visszakérdezéssel', function () {
    Log::spy();

    Http::fake(['api.stripe.com/v1/disputes/*' => Http::response([
        'id' => 'dp_1Oq1aB2eZvKYlo2Cdisputed', 'payment_intent' => 'pi_1', 'amount' => 3_100_000, 'currency' => 'huf', 'status' => 'lost',
        'balance_transactions' => [
            ['amount' => -3_100_000, 'created' => 1775037660, 'fee' => 100, 'currency' => 'zzz'],
        ],
    ])]);

    $found = $this->gateway->findDispute('dp_1Oq1aB2eZvKYlo2Cdisputed');

    expect($found)->not->toBeNull()
        ->and($found?->fee)->toBeNull();

    Log::shouldHaveReceived('error')->once();
});

it('az EUR-ban terhelt, HUF-ban fillérre elszámolt mozgás olvasható: a terhelési összeg pontos, az elszámolási egyszer kerekít (E2E 2026-10-13)', function () {
    // Valódi teszt-mód adat: 20,32 EUR → 739841 (7 398,41 Ft). Szigorúan
    // olvasva ez „nem osztható", az egész tranzakció olvashatatlan lett, és a
    // sikeres EUR-fizetésünk unknown_transaction-ként maradt nyitva.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_eur', 'amount' => 2032, 'currency' => 'eur'],
        amount: 739_841,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), null);

    expect($page->unreadable)->toBe([])
        ->and($page->transactions[0]->presented?->amountMinor)->toBe(2032)
        ->and($page->transactions[0]->presented?->currency->code)->toBe('EUR')
        ->and($page->transactions[0]->gross->amountMinor)->toBe(7_398)
        ->and($page->transactions[0]->gross->currency->code)->toBe('HUF');
});

it('az azonos pénznemű HUF-mozgás továbbra is szigorú: a maradék olvashatatlan, nem kerekít', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_huf', 'amount' => 739_841, 'currency' => 'huf'],
        amount: 739_841,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), null);

    expect($page->transactions)->toBe([])
        ->and($page->unreadable)->not->toBe([]);
});

it('az EUR-ban visszatérített, HUF-ban elszámolt (negatív) mozgás is olvasható', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response(balance_page(
        ['id' => 're_eur', 'object' => 'refund', 'payment_intent' => 'pi_eur', 'amount' => 2032, 'currency' => 'eur'],
        type: 'refund',
        amount: -739_850,
    ))]);

    $page = $this->gateway->balanceTransactions(now()->subDay(), now(), null);

    expect($page->unreadable)->toBe([])
        ->and($page->transactions[0]->gross->amountMinor)->toBe(-7_399)
        ->and($page->transactions[0]->presented?->currency->code)->toBe('EUR');
});

<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\Payment\ClosedDocumentMoney;
use App\Modules\Payments\Domain\Payment\ConcurrentPaymentChange;
use App\Modules\Payments\Domain\Payment\ForbiddenPaymentTransition;
use App\Modules\Payments\Domain\Payment\GatewayWouldNotCancel;
use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * SCA és MIT a valódi adapteren mérve (specifikáció 12.3).
 *
 * A Null driver mindent sikeresnek mond — szándékosan, mert egy fake nem
 * utánozhat 3DS-t. Ezek az utak viszont pont a szolgáltató válaszairól
 * szólnak, tehát a Stripe adapter fut, `Http::fake` mögött.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customer = untaxed_customer(app(Customers::class)->create('Fizető Kft.')->id);
    $subscription = app(Subscriptions::class)->create($this->customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $this->documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($this->documentId);

    $this->payments = app(Payments::class);
    $this->method = $this->payments->storePaymentMethod(stripe_customer_on_file($this->customer, 'cus_Pr0beSeeded01'), 'pm_teszt', 'visa', '4242');
});

afterEach(fn () => Carbon::setTestNow());

function stripe_body(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")),
        true, 512, JSON_THROW_ON_ERROR
    );

    return $decoded;
}

it('a VISSZAJÁTSZOTT értesítés nem ad MÁSODIK riadót, és a rendes visszatérítés SEMMILYET', function () {
    // A negyedik kör S-o-ja és S-l-je egyben, és mindkettő csak EZEN az úton
    // mérhető: a `recordSettlement()` ismételt belépése nem a `payDocument()`-ből
    // jön — ott a gyógyító ág a `paid` bizonylatnál már nem fut —, hanem egy
    // visszajátszott szolgáltatói értesítésből a `syncFromProvider()`-en át.
    //
    // Az első alakom ezt a `payDocument()`-tel próbálta mérni, és a
    // reviewer mutációi TÚLÉLTÉK: a teszt zöld volt, mert a mért kódsor le sem
    // futott. Egy őr, ami nem éri el, amit őriz.
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];
    $succeeded = ['status' => 'succeeded'] + $intent;

    // EGY sorozat, nem két `Http::fake()` hívás. A második `fake()` nem
    // cseréli le az elsőt ugyanarra az URL-mintára — az első találat nyer —,
    // és az első alakom emiatt a visszakérdezésre is a `requires_action`
    // választ kapta: a fizetés nem mozdult, és a teszt a rossz dolgon bukott.
    // Ez a repóban már egyszer megtanult lecke volt.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response($succeeded)),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction);

    // A vevő elvégzi a 3DS-t: a szolgáltató szerint a fizetés kész.
    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        // Semmi túllépés: a helyesbítő még nem létezik.
        ->and(DB::table('outbox_events')->where('name', 'payment.money_exceeds_outstanding')->count())->toBe(0);

    // MOST jön egy teljesen RENDES részleges visszatérítés.
    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Rendes részleges visszatérítés',
        'k-rendes',
    );

    // És a szolgáltató visszajátssza ugyanazt az értesítést — ez a
    // `recordSettlement()` saját doc-blockja szerint a NORMÁLIS eset.
    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    // Semmi nem érkezett, a visszajáró már helyesen ül a 2400-on. Egy riadó
    // itt minden részlegesen visszatérített vevőnél elsülne — és egy lista,
    // ami mindig szól, három hónap alatt megtanítja az üzemeltetést, hogy ne
    // nézze meg.
    expect(DB::table('outbox_events')->where('name', 'payment.money_exceeds_outstanding')->count())->toBe(0);
});

it('a TÚLLÉPŐ pénz riadója EGYSZER szól, visszajátszott értesítésre is', function () {
    // Az S-o. Itt a helyesbítő a pénz megérkezése ELŐTT van — tehát a
    // szolgáltatói visszaigazolás valóban túllépő összeget hoz —, és a
    // szolgáltató kétszer mondja el ugyanazt.
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];
    $succeeded = ['status' => 'succeeded'] + $intent;

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response($succeeded)),
    ]);

    $this->payments->payDocument($this->documentId, $this->method->id);

    // A helyesbítő MÉG az előtt, hogy a pénz leszállna.
    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Reklamáció',
        'k-elotte',
    );

    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);
    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    // Egy riadó, nem kettő. Egy listán, aminek az a rendeltetése, hogy ember
    // nézi meg, az ismétlés zaj — és pont ez volt az, amiért a behajtási
    // oldalon a tizenkétszeres riadó blokkoló lett.
    expect(DB::table('outbox_events')->where('name', 'payment.money_exceeds_outstanding')->count())->toBe(1);

    /** @var object{payload: string} $alarm */
    $alarm = DB::table('outbox_events')->where('name', 'payment.money_exceeds_outstanding')->first();

    /** @var array<string, mixed> $payload */
    $payload = json_decode($alarm->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['amount_minor'])->toBe(31_000)
        ->and($payload['outstanding_minor'])->toBe(26_000);
});

it('az ÚTON LÉVŐ fizetés nem szedi be a helyesbítés előtti összeget', function () {
    // A második reviewer S-a-ja. A `collect()` a MEGLÉVŐ élő fizetést a
    // kintlévőség kiszámítása ELŐTT adja vissza — tehát egy erős
    // hitelesítésre váró fizetés a helyesbítő után is az EREDETI összegen
    // jött volna vissza, a vevő befejezte volna a 3DS-t, és kifizette volna a
    // teljes számlát, miközben jóváírás van a kezében.
    //
    // Nem csökkentjük némán: az utasítás már a szolgáltatónál van, onnan nem
    // vehető lejjebb. De nem is engedjük át. Aki a helyesbítőt kiadta, annak
    // előbb le kell mondania ezt a fizetést — és a riadó az, amiből megtudja.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_requires_action'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction);

    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Reklamáció',
        'k-utkozes',
    );

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        // SAJÁT TÍPUS, és ezt az állítás is kimondja. Egy sima
        // `InvalidArgumentException` a behajtási létrában „a mi oldalunk
        // elromlott"-ként olvasódott, tizenkét halasztással és egy hamis
        // üzemeltetési riadóval — a típus az, ami megkülönbözteti.
        ->toThrow(PaymentExceedsOutstanding::class, 'Cancel the payment before collecting again');

    // A riadó a nyom: a `ventpay.outbox.alarms` listán van, tehát valaki
    // ránéz — vagy ránéz majd, amint a ventMail él (HUMAN-QUEUE #26).
    $alarm = DB::table('outbox_events')->where('name', 'payment.exceeds_outstanding')->first();

    expect($alarm)->not->toBeNull();

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $alarm->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['outstanding_minor'])->toBe($payload['amount_minor'] - 5_000);

    // ÉS EGYSZER SZÓL. A behajtási létra minden passzban ideér, amíg valaki
    // fel nem oldja az ütközést — egy olyan listán, aminek az a rendeltetése,
    // hogy ember nézi meg, tizenkét azonos bejegyzés nem riadó, hanem zaj.
    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(PaymentExceedsOutstanding::class);

    expect(DB::table('outbox_events')->where('name', 'payment.exceeds_outstanding')->count())->toBe(1);
});

it('a 3DS-t kérő első fizetés átirányítási adatot ad, nem hibát', function () {
    // On-session: a fogyasztó app elviszi a vevőt a kihíváshoz. A fizetés nem
    // bukott — várakozik.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_requires_action'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction)
        ->and($payment->state->needsCustomer())->toBeTrue()
        ->and($payment->state->isFinal())->toBeFalse();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.requires_action')->first();

    expect($event)->not->toBeNull();

    $payload = json_decode($event->payload, true);

    // HUMAN-QUEUE #25/#90 (a), tulajdonosi döntés 2026-10-15: a kimenő
    // eseményben a SAJÁT, rövid élettartamú átirányító címünk áll — a PSP
    // címe (`pi_…`, `client_secret`) sem az outboxba, sem a kézbesítési
    // sorba nem kerül.
    expect($payload['action_url'])->toStartWith(rtrim((string) config('app.url'), '/').'/r/')
        ->and($payload['action_url'])->not->toContain('stripe')
        ->and((string) $event->payload)->not->toContain('hooks.stripe.com')
        ->and($payload['off_session'])->toBeFalse();

    // A cím a vevőt a PSP kihívásához viszi.
    $response = $this->get((string) parse_url($payload['action_url'], PHP_URL_PATH))->assertRedirect();
    expect((string) $response->headers->get('Location'))->toStartWith('https://hooks.stripe.com/');

    // A bizonylat nem lett kifizetett.
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open');
});

it('a 3DS-átirányító lejárt címe 410, az ismeretlen 404 — és semmit nem árul el (#25/#90)', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_requires_action'))]);
    $this->payments->payDocument($this->documentId, $this->method->id);
    $payload = json_decode((string) DB::table('outbox_events')->where('name', 'payment.requires_action')->value('payload'), true);
    $path = (string) parse_url($payload['action_url'], PHP_URL_PATH);

    $this->get('/r/'.str_repeat('A', 43))->assertNotFound();

    Carbon::setTestNow(Carbon::now()->addHours((int) config('ventpay.payments.action_link_hours') + 1));
    $this->get($path)->assertStatus(410)->assertDontSee('stripe');
    Carbon::setTestNow();

    // A tárban a cím titkosítva áll, a token csak hash-ként.
    $row = DB::table('payment_action_links')->first();
    expect((string) $row->url_encrypted)->not->toContain('stripe')
        ->and((string) $row->token_hash)->not->toBe(basename($path));
});

it('a MIT-en kért hitelesítés NEM néma újrapróbálás — értesítés keletkezik', function () {
    // Specifikáció 12.3 és a payments szabály: `authentication_required`
    // esetén nincs néma retry. A rendszer egyetlen hívást tesz, és eseményt
    // ad, hogy a vevő on-session megerősítsen.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake([
        'api.stripe.com/*' => Http::response(stripe_body('payment_intent_authentication_required'), 402),
    ]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction)
        ->and($payment->failureCode)->toBe(GatewayFailure::AuthenticationRequired->value);

    // EGY hívás ment ki, nem kettő.
    Http::assertSentCount(1);

    // És egyetlen kísérlet van rögzítve, nem kettő.
    expect(DB::table('payment_attempts')->count())->toBe(1);

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.requires_action')->first();
    $payload = json_decode($event->payload, true);

    expect($payload['off_session'])->toBeTrue();
});

it('a csalárdnak jelölt kártyát a bukás után AZONNAL leválasztja', function () {
    // `.claude/rules/payments.md`: nulla retry ÉS azonnali leválasztás. A
    // nulla retry önmagában kevés — a token bent maradva a következő
    // megújításnál újra próbálkozik.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push([
            'error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'fraudulent',
                'payment_intent' => ['id' => 'pi_probe', 'status' => 'requires_payment_method'],
            ],
        ], 402)
        ->push(['id' => 'pm_teszt', 'object' => 'payment_method'], 200),
    ]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::Fraudulent->value);

    /** @var object{detached_at: ?string, detached_reason: ?string} $method */
    $method = DB::table('payment_methods')->where('id', $this->method->id)->first();

    expect($method->detached_at)->not->toBeNull()
        ->and($method->detached_reason)->toBe(GatewayFailure::Fraudulent->value);

    // A mandátum a kártyával együtt visszavonva: a hozzájárulás EGY kártyára
    // szólt, és nem éli túl azt.
    expect(DB::table('mandates')->whereNull('revoked_at')->count())->toBe(0);

    // A leválasztás tényleg a szolgáltatóhoz is ment.
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/detach'));
});

it('a pénzhiány miatt bukott kártya viszont marad — az újrapróbálható', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::InsufficientFunds->value);

    expect(DB::table('payment_methods')->where('id', $this->method->id)->value('detached_at'))->toBeNull();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.failed')->first();
    $payload = json_decode($event->payload, true);

    expect($payload['retryable'])->toBeTrue()
        ->and($payload['needs_customer'])->toBeFalse();
});

it('a leválasztott kártyát nem lehet újra megterhelni', function () {
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pm_teszt', 'object' => 'payment_method'])]);

    $this->payments->detachPaymentMethod($this->method->id, 'customer_request');

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('payments')->count())->toBe(0);
});

it('az elutasított kártya után a vevő ADHAT másikat — és azzal fizet', function () {
    // A korábbi neve az ellenkezőjét mondta annak, amit mért. Az állapotgép
    // szerint az elutasított kártya `requires_payment_method`-ba esik, „a
    // szándék él, a vevő adhat másikat" — ehhez viszont kellett egy kódút.
    // Nélküle a fizetés a leválasztott kártyára volt szögezve, és a bizonylat
    // SEMELYIK kártyával nem volt beszedhető.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        // The declined intent is cancelled before a new one opens (#30).
        ->push(stripe_body('payment_intent_canceled'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $first = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($first->state)->toBe(PaymentState::RequiresPaymentMethod);

    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');
    $retried = $this->payments->retryWith($first->id, $other->id);

    expect($retried->id)->toBe($first->id)
        ->and($retried->state)->toBe(PaymentState::Succeeded)
        ->and($retried->paymentMethodId)->toBe($other->id);

    // Egy fizetés, KÉT kísérlet — és ez a történet az, amiből a dunning dönt.
    expect(DB::table('payments')->count())->toBe(1)
        ->and(DB::table('payment_attempts')->where('payment_id', $first->id)->count())->toBe(2);

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid');
});

it('a bizonytalan kimenetelű fizetést nem lehet másik kártyával újrapróbálni', function () {
    // Ez volna a kétszeres terhelés kényelmes útja: „nem tudom, mi lett,
    // próbáljuk másik kártyával".
    Http::fake(['api.stripe.com/*' => Http::response('<html>502</html>', 502)]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Unknown);

    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');

    expect(fn () => $this->payments->retryWith($payment->id, $other->id))
        ->toThrow(ForbiddenPaymentTransition::class);

    // És lemondani sem lehet: a bizonylat felszabadítása a második terhelés.
    expect(fn () => $this->payments->cancel($payment->id, 'feladom'))
        ->toThrow(ForbiddenPaymentTransition::class);

    Http::assertSentCount(1);
});

it('a feladott fizetés lemondható, és a bizonylat újra beszedhető', function () {
    // A vevő otthagyta a 3DS képernyőt. A lemondás a tisztességes kiút: a
    // bizonylat szabad, a próbálkozás története megmarad.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_requires_action'), 200)
        // A lemondás a SZOLGÁLTATÓNÁL történik meg előbb: a nyitva hagyott
        // 3DS-kihívást a vevő különben befejezhetné, és fizetne egy olyan
        // számláért, amit közben más beszedett.
        ->push(['id' => stripe_body('payment_intent_requires_action')['id'], 'object' => 'payment_intent', 'status' => 'canceled'], 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $abandoned = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($abandoned->state)->toBe(PaymentState::RequiresAction);

    $canceled = $this->payments->cancel($abandoned->id, 'a vevő otthagyta a megerősítést');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/cancel'));

    expect($canceled->state)->toBe(PaymentState::Canceled);

    // Most már nyitható új fizetés ugyanarra a bizonylatra.
    $fresh = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($fresh->id)->not->toBe($abandoned->id)
        ->and($fresh->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('payments')->count())->toBe(2);
});

it('a rendezett fizetést nem lehet lemondani vagy újrapróbálni', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_succeeded'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');

    expect(fn () => $this->payments->cancel($payment->id, 'meggondoltam'))
        ->toThrow(ForbiddenPaymentTransition::class)
        ->and(fn () => $this->payments->retryWith($payment->id, $other->id))
        ->toThrow(ForbiddenPaymentTransition::class);
});

it('másik ügyfél kártyájával nem lehet újrapróbálni', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $stranger = untaxed_customer(app(Customers::class)->create('Idegen Kft.')->id);
    $theirCard = $this->payments->storePaymentMethod($stranger, 'pm_idegen', 'visa', '1111');

    expect(fn () => $this->payments->retryWith($payment->id, $theirCard->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a leválasztás akkor is megtörténik nálunk, ha a szolgáltató nem válaszol', function () {
    // Fail-closed. A szolgáltatót előbb hívva egy rossz perce a kártyát itt
    // hagyná a fájlban — és ami megakadályozza az újraterhelést, az EZ a sor,
    // nem az övék.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push([
            'error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'stolen_card',
                'payment_intent' => ['id' => 'pi_probe', 'status' => 'requires_payment_method'],
            ],
        ], 402)
        ->push(['error' => ['type' => 'api_error']], 500),
    ]);

    // A fizetés eredménye VISSZATÉR — nem kivétel: a művelet lezárult, a
    // `payment.failed` esemény kiment, és egy 500 a hívónak azt üzenné, hogy
    // semmi nem történt.
    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::CardStolen->value);

    // Nálunk leválasztva, a mandátum visszavonva.
    expect(DB::table('payment_methods')->where('id', $this->method->id)->value('detached_at'))
        ->not->toBeNull()
        ->and(DB::table('mandates')->whereNull('revoked_at')->count())->toBe(0);

    // És a szolgáltatói fele nyomot hagy, hogy újrapróbálható legyen.
    expect(DB::table('outbox_events')->where('name', 'payment_method.detach_failed')->count())->toBe(1);
});

it('a szolgáltató saját 500-asa is ISMERETLEN kimenetel, nem bukás', function () {
    // A kérdés nem az, hogy olvasható volt-e az üzenet — egy
    // `{"error":{"type":"api_error"}}` 500-zal tökéletesen olvasható, és
    // semmit nem mond arról, létrejött-e a terhelés. A kérdés az, hogy a
    // szolgáltató DÖNTÖTT-e. Egy 5xx épp az, amikor nem: a Stripe saját
    // útmutatása ilyenkor ugyanazzal a kulccsal való újrapróbálás.
    Http::fake(['api.stripe.com/*' => Http::response(['error' => ['type' => 'api_error']], 500)]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Unknown);

    // A bizonylat nem szabadult fel.
    $again = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($again->id)->toBe($payment->id)
        ->and(DB::table('payments')->count())->toBe(1);

    Http::assertSentCount(1);
});

it('a válasz nélküli hívás — timeout — sem tűnik el nyomtalanul', function () {
    // A leggyakoribb „nem tudjuk": nincs válasz. Nyersen kiszállva a fizetési
    // folyamatból se állapot, se esemény nem marad — a bizonylatot egy olyan
    // fizetés zárolja, amire soha senki nem néz rá többé, miközben a terhelés
    // simán kimehetett.
    Http::fake(fn () => throw new ConnectionException('cURL error 28'));

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Unknown)
        ->and(DB::table('outbox_events')->where('name', 'payment.outcome_unknown')->count())->toBe(1);
});

it('a leválasztás timeoutja sem nyeli el a fizetés eredményét', function () {
    // Ugyanaz a gyökér: a `GatewayCallFailed` elkapva volt, a
    // `ConnectionException` nem — és a hívó 500-at kapott egy lezárult
    // művelet után, a szolgáltatói token pedig nyomtalanul ott maradt.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    $calls = 0;

    Http::fake(function () use (&$calls) {
        $calls++;

        if ($calls === 1) {
            return Http::response([
                'error' => [
                    'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'stolen_card',
                    'payment_intent' => ['id' => 'pi_probe', 'status' => 'requires_payment_method'],
                ],
            ], 402);
        }

        throw new ConnectionException('cURL error 28');
    });

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::CardStolen->value)
        ->and(DB::table('payment_methods')->where('id', $this->method->id)->value('detached_at'))
        ->not->toBeNull()
        ->and(DB::table('outbox_events')->where('name', 'payment_method.detach_failed')->count())->toBe(1);
});

it('ha a szolgáltató nem mondja le, a bizonylat sem szabadul fel', function () {
    // A helyes sorrend itt fordított, mint a leválasztásnál: a leválasztás
    // minket állít le, tehát a mi sorunk számít; a lemondás ŐKET, tehát a
    // szolgáltató megerősítése nélkül a dokumentumot nem szabad elengedni.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_requires_action'), 200)
        ->push(['error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state']], 400),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect(fn () => $this->payments->cancel($payment->id, 'feladom'))
        ->toThrow(GatewayWouldNotCancel::class);

    expect(DB::table('payments')->where('id', $payment->id)->value('state'))->toBe('requires_action');
});

it('a 3DS-re váró fizetést nem lehet MÁSIK kártyával megpróbálni', function () {
    // A kihívás él a szolgáltatónál: a vevő befejezheti. Egy második kísérlet
    // két élő szándékot jelent egy számlára — és ha a vevő visszamegy az
    // elsőhöz, kétszer fizet.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_requires_action'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');

    expect(fn () => $this->payments->retryWith($payment->id, $other->id))
        ->toThrow(ForbiddenPaymentTransition::class);

    Http::assertSentCount(1);
});

it('ha a vevő a lemondás pillanatában fizet, azt NEM dobjuk el', function () {
    // A szolgáltató a lemondást elutasítja, és a hibatestben megmondja, hogy a
    // szándék `succeeded`. Ez a legfontosabb dolog, amit valaha mondani fog
    // erről a fizetésről. Eldobva: a pénz náluk, a bizonylat örökre nyitva, és
    // a fizetés olyan állapotban ragad, amit egyetlen út sem mozdít — még a
    // bizonytalan kimenetelűek listája sem tartalmazza.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_requires_action'), 200)
        ->push([
            'error' => [
                'type' => 'invalid_request_error',
                'code' => 'payment_intent_unexpected_state',
                'payment_intent' => [
                    'id' => stripe_body('payment_intent_requires_action')['id'], 'status' => 'succeeded',
                    'amount' => 3_100_000, 'currency' => 'huf',
                ],
            ],
        ], 400),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $settled = $this->payments->cancel($payment->id, 'feladom');

    expect($settled->state)->toBe(PaymentState::Succeeded)
        ->and($settled->settledAt)->not->toBeNull();

    // És a rendezés minden következménye lefutott.
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1);
});

it('a bizonytalan kimenetelű visszatérítésről VISSZAKÉRDEZÜNK, nem újraküldjük', function () {
    // Ugyanaz az érvelés, mint a terhelésnél: egy timeoutolt visszatérítés
    // elhagyta a gépet. De a visszakérdezés OLVASÁS kell legyen: a létrehozó
    // végpont újraküldése csak addig kérdés, amíg a szolgáltató
    // idempotencia-kulcsa él (a Stripe-nál egy nap), utána második
    // visszatérítés. És a válasz szemantikája is más: egy 4xx egy kérdésre
    // („már visszatérítve") épp azt bizonyítja, hogy a pénz KIMENT.
    $refundPosts = 0;

    // EGY fake, kérésre válaszolva: a `Http::fake` hívások összeadódnak, és az
    // első illeszkedő minta nyer — egy második regisztráció soha nem futna.
    Http::fake(function ($request) use (&$refundPosts) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        if ($request->method() === 'POST' && str_contains($request->url(), '/refunds')) {
            $refundPosts++;

            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        // A lista a MI azonosítónkat viseli — csak így található meg egy olyan
        // visszatérítés, aminek a referenciája sosem ért el hozzánk.
        $key = (string) DB::table('refunds')->value('idempotency_key');

        return Http::response(['object' => 'list', 'data' => [[
            'id' => 're_x', 'object' => 'refund', 'status' => 'succeeded',
            'amount' => 1_000_000, 'currency' => 'huf',
            'metadata' => ['ventpay_refund_id' => $key],
        ]]], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $uncertain = $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    expect($uncertain->state)->toBe(PaymentState::Unknown)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_outcome_unknown')->count())->toBe(1);

    $resolved = $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    expect($resolved->id)->toBe($uncertain->id)
        ->and($resolved->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('refunds')->count())->toBe(1);

    // A visszakérdezés GET volt: MÁSODIK visszatérítési kérés nem ment ki.
    expect($refundPosts)->toBe(1);

    Http::assertSent(fn ($request): bool => $request->method() === 'GET'
        && str_contains($request->url(), '/refunds'));
});

it('ha a visszakérdezés sem tudja meg, a visszatérítés BIZONYTALAN marad', function () {
    // Bizonyíték nélkül nem mozdul. Bukottnak írva kiesne a plafonból, és egy
    // új hivatkozás másodszor is visszaküldené a pénzt.
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        return $request->method() === 'POST'
            ? Http::response(['error' => ['type' => 'api_error']], 500)
            : Http::response(['object' => 'list', 'data' => []], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund(
        $payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-1'
    );

    $still = $this->payments->refund(
        $payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-1'
    );

    expect($still->state)->toBe(PaymentState::Unknown);

    // És a plafon zárva marad: MÁSIK hivatkozással sem megy ki újabb.
    expect(fn () => $this->payments->refund(
        $payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-2'
    ))->toThrow(RefundTooLarge::class);
});

it('üres vagy szemét hivatkozással nem lehet visszatéríteni', function () {
    // Üres hivatkozásnál minden visszatérítés ugyanarra a kulcsra esne, tehát
    // a második — más összegű — némán az elsőt adná vissza: se kivétel, se
    // esemény, se pénzmozgás.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_succeeded'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    foreach (['', ' ', str_repeat('x', 65), '../etc', 'a b'] as $bad) {
        expect(fn () => $this->payments->refund(
            $payment->id, Money::of(100, $huf), 'duplicate', $bad
        ))->toThrow(InvalidArgumentException::class);
    }

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a lemondás közben elmozduló fizetést nem írja felül', function () {
    // A `settleFromCancel` az egyetlen írás volt a fájlban, ami nem nézte meg,
    // tényleg ő mozdította-e a sort. Enélkül: kifizetettre állított bizonylat
    // egy bukottként nyilvántartott fizetés mellett, plusz egy auditsor egy
    // átmenetről, ami meg sem történt.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_requires_action'), 200)
        ->push([
            'error' => [
                'type' => 'invalid_request_error', 'code' => 'payment_intent_unexpected_state',
                'payment_intent' => ['id' => stripe_body('payment_intent_requires_action')['id'], 'status' => 'succeeded'],
            ],
        ], 400),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced, $payment): void {
        if ($raced || ! str_contains($query, 'update "payments"')) {
            return;
        }

        $raced = true;

        // Egy másik szál közben lezárja a fizetést.
        DB::table('payments')->where('id', $payment->id)->update(['state' => 'failed']);
    });

    expect(fn () => $this->payments->cancel($payment->id, 'feladom'))
        ->toThrow(ConcurrentPaymentChange::class);

    expect($raced)->toBeTrue()
        // A bizonylat NEM lett kifizetett egy bukott fizetés mellett.
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(0);
});

it('a visszakérdezés ELLENŐRZI az összeget — egy címke nem bizonyíték', function () {
    // Az írási út kötelezően a kérdéshez méri a választ (`settledAmount`), és
    // ki is mondja, miért: ez az egyetlen réteg, ami a kettőt egyszerre látja.
    // Az olvasási út ugyanerre a pénzre gyengébb mércét használt — pont abban
    // az ágban, amit az elveszett igazság után való döntésre írtunk.
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        if ($request->method() === 'POST') {
            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        $key = (string) DB::table('refunds')->value('idempotency_key');

        // A MI címkénket viseli, de a szolgáltató szerint 1 Ft ment vissza.
        return Http::response(['object' => 'list', 'data' => [[
            'id' => 're_x', 'object' => 'refund', 'status' => 'succeeded',
            'amount' => 100, 'currency' => 'huf',
            'metadata' => ['ventpay_refund_id' => $key],
        ]]], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    expect(fn () => $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    ))->toThrow(GatewayContradiction::class);

    // És nem írtunk be rendezettként egy összeget, amit senki nem küldött.
    expect(DB::table('refunds')->where('state', 'succeeded')->count())->toBe(0);
});

it('idegen visszatérítést nem tulajdonítunk el', function () {
    // Ugyanannak a fizetésnek lehet más úton keletkezett visszatérítése — egy
    // admin a szolgáltató felületéről, vagy egy korábbi rendszer. A címke az,
    // ami a miénket megkülönbözteti; enélkül a másét könyvelnénk el.
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        if ($request->method() === 'POST') {
            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        return Http::response(['object' => 'list', 'data' => [
            ['id' => 're_masik', 'object' => 'refund', 'status' => 'succeeded',
                'amount' => 1_000_000, 'currency' => 'huf', 'metadata' => ['ventpay_refund_id' => 'valaki_mase']],
            ['id' => 're_cimke_nelkul', 'object' => 'refund', 'status' => 'succeeded',
                'amount' => 1_000_000, 'currency' => 'huf'],
        ]], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    $still = $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    // Bizonyíték nélkül marad bizonytalan — a plafon zárva.
    expect($still->state)->toBe(PaymentState::Unknown);
});

it('a bizonytalanság feloldása a bukás irányában is hallható', function () {
    // Némán `failed`-re állítva a korábban felharsant riadó soha nem záródik:
    // az operátor nyitott kérdést lát egy rég eldőlt visszatérítésen.
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        if ($request->method() === 'POST') {
            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        $key = (string) DB::table('refunds')->value('idempotency_key');

        return Http::response(['object' => 'list', 'data' => [[
            'id' => 're_x', 'object' => 'refund', 'status' => 'failed',
            'amount' => 1_000_000, 'currency' => 'huf',
            'metadata' => ['ventpay_refund_id' => $key],
        ]]], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    $resolved = $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    expect($resolved->state)->toBe(PaymentState::Failed)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_failed')->count())->toBe(1);
});

it('a fiók-ellenőrzés az OLVASÁSRA is vonatkozik', function () {
    // Két kimenő út van, és a „nem hívunk olyan fiókot, amit senki nem írt
    // le" szabály attól szabály, hogy mindkettőre áll.
    DB::table('gateway_accounts')->update(['livemode' => true]);

    Http::fake(['api.stripe.com/*' => Http::response(['object' => 'list', 'data' => []])]);

    expect(fn () => app(PaymentGateway::class)->findRefund(
        'pi_probe', 'akarmi', Money::of(1, new Currency('HUF', 0))
    ))->toThrow(RuntimeException::class);

    Http::assertNothingSent();
});

it('az átválthatatlan összeg is „nincs bizonyíték", nem kivétel', function () {
    // Kétféle olvashatatlan összeg van — a hiányzó és az, amit ez az adapter
    // nem tud átváltani (a HUF-nál a százzal nem osztható). A szabály, hogy
    // „az olvashatatlan összeg semmit nem bizonyít", mindkettőre kell álljon;
    // különben egy lekérdezésből kivétel szökik ki, és az `unknown` feloldása
    // helyett a hívó egy 500-at kap.
    Http::fake(function ($request) {
        if (str_contains($request->url(), '/payment_intents')) {
            return Http::response(stripe_body('payment_intent_succeeded'), 200);
        }

        if ($request->method() === 'POST') {
            return Http::response(['error' => ['type' => 'api_error']], 500);
        }

        $key = (string) DB::table('refunds')->value('idempotency_key');

        return Http::response(['object' => 'list', 'data' => [[
            'id' => 're_x', 'object' => 'refund', 'status' => 'succeeded',
            // Nem százzal osztható: a HUF-szabály szerint ilyet a Stripe nem
            // küldhet, és ha mégis, az a szabály megdőlése — nem bizonyíték.
            'amount' => 1_000_050, 'currency' => 'huf',
            'metadata' => ['ventpay_refund_id' => $key],
        ]]], 200);
    });

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    $still = $this->payments->refund(
        $payment->id, Money::of(10_000, $huf), 'duplicate', 'ticket-1'
    );

    expect($still->state)->toBe(PaymentState::Unknown);
});

it('egy elutasított off-session fizetés után a következő terhelés ÚJ KÍSÉRLET a szolgáltatónál — nem a régi választ adja vissza', function () {
    // Stripe leaves a declined intent in `requires_payment_method`, which is
    // live. Returned as it was, every later dunning rung "failed" without the
    // card being asked, and the schedule ran out on a single decline.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_canceled'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);
    expect($first->state)->toBe(PaymentState::RequiresPaymentMethod);

    $second = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // The decline, the cancel of the declined intent (#30), the new attempt.
    Http::assertSentCount(3);

    expect($second->id)->toBe($first->id)
        ->and($second->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('payment_attempts')->where('payment_id', $first->id)->count())->toBe(2)
        // Two keys: the second attempt is a new question to the provider.
        ->and(DB::table('payment_attempts')->where('payment_id', $first->id)->distinct()->count('idempotency_key'))->toBe(2);
});

it('az ügyfélre váró (requires_action) élő fizetést a következő terhelés NEM kérdezi újra némán', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_authentication_required'), 402)]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);
    $second = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    Http::assertSentCount(1);
    expect($second->id)->toBe($first->id)->and($second->state)->toBe(PaymentState::RequiresAction);
});

function stripe_decline(string $code, ?string $declineCode = null): array
{
    return ['error' => array_filter([
        'type' => 'card_error',
        'code' => $code,
        'decline_code' => $declineCode,
        'message' => 'declined',
        'payment_intent' => [
            'id' => 'pi_decline_'.$code,
            'object' => 'payment_intent',
            'amount' => 3100000,
            'currency' => 'huf',
            // Where Stripe leaves an off-session confirm that failed — also
            // for authentication_required.
            'status' => 'requires_payment_method',
            'livemode' => false,
        ],
    ])];
}

it('a retry kimenő kérése off-session, a saját mandátum-azonosítónk nélkül, új idempotencia-kulccsal', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_canceled'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $this->payments->chargeOffSession($this->documentId, $this->method->id);
    $this->payments->chargeOffSession($this->documentId, $this->method->id);

    $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();

    // Between the two: the declined intent cancelled at the provider (#30).
    expect($requests[1]->url())->toEndWith('/cancel');

    $second = $requests[2];

    // `off_session`, and NO `mandate` parameter: the consent is the card
    // saved for off-session use, and our own mandate id quoted to the
    // provider is a renewal refused with "no such mandate" (HUMAN-QUEUE #119).
    // And the provider's own customer, never ours: the card hangs from it.
    expect($second->body())->toContain('off_session')
        ->and($second->body())->toContain('customer=cus_Pr0beSeeded01')
        ->and($second->body())->not->toContain('mandate=')
        ->and($second->header('Idempotency-Key')[0])->not->toBe($requests[0]->header('Idempotency-Key')[0]);
});

it('NEM próbál újra, ha az elutasítás oka nem újrapróbálható — authentication_required vagy lejárt kártya', function (array $body) {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::response($body, 402)]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    try {
        $this->payments->chargeOffSession($this->documentId, $this->method->id);
    } catch (InvalidArgumentException) {
        // A detached card refuses outright — also no second question.
    }

    $charges = Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'payment_intents'))->count();

    expect($charges)->toBe(1)
        ->and(DB::table('payment_attempts')->where('payment_id', $first->id)->count())->toBe(1);
})->with([
    'authentication_required' => [stripe_decline('authentication_required')],
    'expired_card' => [stripe_decline('expired_card')],
]);

it('egy portálon (mandátum nélkül) indított, elutasított fizetést az off-session terhelés NEM próbálja újra CIT-ként — lemondja, és valódi MIT-et indít', function () {
    // Régen a portálfizetés érintetlenül visszajött, és minden dunning-fok
    // kártyakérdezés nélkül „bukott". Most: a portál intentje lemondva (egy
    // elhagyott oldal később sem erősítheti meg), és egy mandátumos, off-session
    // kérés megy ki — ügyfél által indított retry mandátum nélkül soha.
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_canceled'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $first = $this->payments->payDocument($this->documentId, $this->method->id);
    expect($first->state)->toBe(PaymentState::RequiresPaymentMethod);

    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    $charged = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();

    Http::assertSentCount(3);
    expect($requests[1]->url())->toEndWith('/cancel')
        ->and($requests[2]->body())->toContain('off_session')
        ->and($requests[2]->body())->not->toContain('mandate=')
        ->and($charged->id)->not->toBe($first->id)
        ->and($charged->mandateId)->not->toBeNull();
});

it('az on-session fizetés egy elutasított fizetésen továbbra is kérés nélkül tér vissza', function () {
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $first = $this->payments->payDocument($this->documentId, $this->method->id);
    $again = $this->payments->payDocument($this->documentId, $this->method->id);

    Http::assertSentCount(1);
    expect($again->id)->toBe($first->id);
});

it('nem nyitott (érvénytelenített) dokumentumon a retry nem terhel', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $this->payments->chargeOffSession($this->documentId, $this->method->id);

    DB::table('billing_documents')->where('id', $this->documentId)->update(['status' => 'void', 'voided_at' => now()]);

    try {
        $this->payments->chargeOffSession($this->documentId, $this->method->id);
    } catch (InvalidArgumentException) {
    }

    Http::assertSentCount(1);
});

it('egy félbeszakadt retry (a szolgáltató már terhelt, a rögzítés meghalt) után a következő terhelés NEM kérdez új kulccsal — függőben marad', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_canceled'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // The retry reaches the provider, which charges; the process dies before
    // the answer is written. The FIRST attempt-row update is the superseded
    // attempt being marked cancelled (#30), before the charge; the one after
    // the provider answered is the second.
    $updates = 0;
    DB::listen(function ($query) use (&$updates): void {
        if (str_starts_with($query->sql, 'update "payment_attempts"') && ++$updates === 2) {
            throw new RuntimeException('died after the provider answered');
        }
    });

    try {
        $this->payments->chargeOffSession($this->documentId, $this->method->id);
    } catch (RuntimeException) {
    }

    $third = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // The decline, the cancel, the charge — and nothing for the third call.
    Http::assertSentCount(3);
    expect($third->id)->toBe($first->id)
        ->and($third->state)->toBe(PaymentState::RequiresConfirmation);
});

it('a retryWith sem próbál újra, amíg egy kísérlet függőben van', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // An attempt still in doubt on the payment.
    DB::table('payment_attempts')->where('payment_id', $first->id)->update(['state' => 'processing']);

    expect(fn () => $this->payments->retryWith($first->id, $this->method->id))
        ->toThrow(ForbiddenPaymentTransition::class);

    Http::assertSentCount(1);
});

it('jóváírás után a retry előtt a jóváírás-ütközés őre szól — nincs kimenő terhelés', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $this->payments->chargeOffSession($this->documentId, $this->method->id);

    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Reklamáció',
        'k-retry-elott',
    );

    expect(fn () => $this->payments->chargeOffSession($this->documentId, $this->method->id))
        ->toThrow(PaymentExceedsOutstanding::class);

    Http::assertSentCount(1);
});

it('retryWith csak elutasított (requires_payment_method) fizetésből indul — egy megerősítésre váróból nem', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // A payment waiting in requires_confirmation may be mid-confirmation
    // elsewhere; a conditional update from that state to itself protects
    // nothing, and two retries would each carry their own key.
    DB::table('payments')->where('id', $payment->id)->update(['state' => 'requires_confirmation']);

    expect(fn () => $this->payments->retryWith($payment->id, $this->method->id))
        ->toThrow(ForbiddenPaymentTransition::class);

    Http::assertSentCount(1);
});

it('ha a fizetés állapota a retry olvasása és a feltételes UPDATE között elmozdul, a retry leáll — kérés nélkül', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');
    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    // Another worker moves the payment on after this retry read it, before
    // its conditional update.
    $armed = true;
    DB::listen(function ($query) use (&$armed, $payment): void {
        if ($armed && str_contains($query->sql, 'from "payment_attempts"') && str_contains($query->sql, 'exists')) {
            $armed = false;
            DB::table('payments')->where('id', $payment->id)->update(['state' => 'requires_confirmation']);
        }
    });

    expect(fn () => $this->payments->retryWith($payment->id, $this->method->id))
        ->toThrow(ForbiddenPaymentTransition::class);

    Http::assertSentCount(1);
});

it('az érvénytelenített bizonylatra beérkező pénz riaszt, és nem görgeti vissza a rendezést', function () {
    // M6.4b PR 4: egy 3DS-re váró terhelés közben a bizonylat void lesz (a
    // token-rendelésnél a dunning így zár le egy fizetetlen eladást). Ha a
    // vevő MÉGIS befejezi a hitelesítést, a pénz megérkezik — a `markPaid`
    // void bizonylaton hibát dob, és korábban az egész rendezés visszagördült:
    // pénz a bankban, nyom és riasztás nélkül.
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response(['status' => 'succeeded'] + $intent)),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    expect($payment->state)->toBe(PaymentState::RequiresAction);

    DB::table('billing_documents')->where('id', $this->documentId)->update(['status' => 'void', 'voided_at' => now()]);

    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);
    // Egy visszajátszott értesítés nem ad második riadót.
    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    $alarms = DB::table('outbox_events')->where('name', 'payment.money_after_close')->get();

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('void')
        ->and($alarms)->toHaveCount(1)
        ->and(json_decode((string) $alarms[0]->payload, true)['document_status'])->toBe('void')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'payment.money_after_close')->count())->toBe(1);

    // HUMAN-QUEUE #85 (tulajdonosi döntés, 2026-10-15): a pénz könyvelve is,
    // visszajáróként (1100 T / 2400 K) — egyszer, a visszajátszás után is.
    $received = DB::table('outbox_events')->where('name', 'payment.received_on_closed_document')->get();
    $total = (int) DB::table('billing_documents')->where('id', $this->documentId)->value('total_minor');

    expect($received)->toHaveCount(1)
        ->and(json_decode((string) $received[0]->payload, true))->toMatchArray([
            'payment_id' => $payment->id, 'billing_document_id' => $this->documentId, 'amount_minor' => $total,
        ])
        // Determinisztikus azonosító (az outbox-takarítás utáni visszajátszás
        // sem könyvel kétszer) és a rendezés saját árfolyam-napja.
        ->and($received[0]->id)->toBe(ClosedDocumentMoney::idFor($this->context->id(), $payment->id))
        ->and(json_decode((string) $received[0]->payload, true))->toHaveKey('ledger_fx_as_of');
});

it('a TELJESEN HELYESBÍTETT bizonylatra beérkező pénz ugyanúgy riaszt — nem fizetés (HUMAN-QUEUE #65)', function () {
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response(['status' => 'succeeded'] + $intent)),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    expect($payment->state)->toBe(PaymentState::RequiresAction);

    // Egy valódi helyesbítő, a teljes végösszegre, a hitelesítés alatt.
    $documents = app(BillingDocuments::class);
    $document = $documents->find($this->documentId);
    $documents->credit($this->documentId, $document->total, 'Elállás', 'k-teljes');

    expect($documents->find($this->documentId)->status)->toBe(DocumentStatus::Credited);

    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    $alarms = DB::table('outbox_events')->where('name', 'payment.money_after_close')->get();

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('credited')
        ->and($alarms)->toHaveCount(1)
        ->and(json_decode((string) $alarms[0]->payload, true)['document_status'])->toBe('credited')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(0);
});

it('a rendezés és a teljes helyesbítés VERSENYE sem nyeli el a pénzt — riaszt, nem gördül vissza', function () {
    // A biztonsági review lelete (PR #81): a rendezés zár nélkül olvassa a
    // bizonylatot, a `markPaid` zár alatt. Ha közöttük egy teljes helyesbítő
    // commitol, a `markPaid` elutasítása az egész rendezést visszagörgette —
    // pénz a bankban, riasztás nélkül. A rés itt pontosan abban a pillanatban
    // nyílik: a fizetés `succeeded`-re lépése UTÁNI első olvasáskor.
    //
    // SZIMULÁCIÓ, nem valódi párhuzamosság: a figyelő ugyanazon a kapcsolaton,
    // a rendezés tranzakciójában írja át a sort, SQL-szövegre illesztve. Egy
    // lekérdezés-átírás ezt csendben kiütheti — ezért áll lent a `$raced`.
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response(['status' => 'succeeded'] + $intent)),
    ]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $total = (int) DB::table('billing_documents')->where('id', $this->documentId)->value('total_minor');
    $tax = (int) DB::table('billing_documents')->where('id', $this->documentId)->value('tax_minor');

    $settled = false;
    $raced = false;
    DB::listen(function ($query) use (&$settled, &$raced, $total, $tax): void {
        if (! $settled && str_starts_with($query->sql, 'update "payments"') && in_array('succeeded', $query->bindings, true)) {
            $settled = true;

            return;
        }

        if ($settled && ! $raced && str_contains($query->sql, 'from "billing_documents"') && ! str_contains($query->sql, 'for update')) {
            $raced = true;
            DB::table('billing_documents')->where('id', $this->documentId)->update([
                'credited_total_minor' => $total,
                'credited_tax_minor' => $tax,
                'status' => 'credited',
            ]);
        }
    });

    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    $alarms = DB::table('outbox_events')->where('name', 'payment.money_after_close')->get();

    expect($raced)->toBeTrue()
        ->and($alarms)->toHaveCount(1)
        ->and(json_decode((string) $alarms[0]->payload, true)['document_status'])->toBe('credited')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(0)
        ->and(DB::table('payments')->where('id', $payment->id)->value('state'))->toBe('succeeded');
});

it('a LEÁLLÍTOTT gateway-fiók új terhelést és új kártyát nem fogad — a szolgáltatóhoz sem megy hívás (HUMAN-QUEUE #71 b)', function () {
    DB::table('gateway_accounts')->where('provider', 'stripe')->update([
        'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
    ]);
    Http::fake();

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(GatewayTakesNoNewCharges::class)
        ->and(fn () => $this->payments->storePaymentMethod($this->customer, 'pm_uj', 'visa', '1111'))
        ->toThrow(GatewayTakesNoNewCharges::class);

    Http::assertNothingSent();
    expect(DB::table('payments')->count())->toBe(0);
});

it('a leállított fiókon a MÁR FUTÓ ügy folytatódik: a rendezett fizetés visszatéríthető (HUMAN-QUEUE #71 b)', function () {
    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(stripe_body('payment_intent_succeeded'))]);
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    DB::table('gateway_accounts')->where('provider', 'stripe')->update([
        'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
    ]);

    Http::fake(['api.stripe.com/v1/refunds' => Http::response(stripe_body('refund_succeeded'))]);

    $refund = $this->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'requested_by_customer', 'ticket-71');

    expect($refund->state->value)->toBe('succeeded');
});

it('a leállított fiókon az ÚJRAPRÓBÁLÁS is új terhelés — elutasítva, a régi intentet sem mondja le (PR #87 review)', function () {
    Http::fake(['api.stripe.com/*' => Http::sequence()->push(stripe_body('payment_intent_card_declined'), 402)]);
    $first = $this->payments->payDocument($this->documentId, $this->method->id);
    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');

    expect($first->state)->toBe(PaymentState::RequiresPaymentMethod);

    DB::table('gateway_accounts')->where('provider', 'stripe')->update([
        'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
    ]);
    Http::fake();

    expect(fn () => $this->payments->retryWith($first->id, $other->id))
        ->toThrow(GatewayTakesNoNewCharges::class);

    Http::assertNothingSent();
    expect(DB::table('payment_attempts')->where('payment_id', $first->id)->count())->toBe(1);
});

it('a leállított fiókon a FÉLBESZAKADT rendezés befejeződik — az nem új terhelés (HUMAN-QUEUE #71 b)', function () {
    // A pénz nálunk rendezve, a bizonylat még nyitott: egy megszakadt írás.
    DB::table('payments')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $this->documentId,
        'customer_id' => $this->customer, 'payment_method_id' => $this->method->id, 'state' => 'succeeded',
        'amount_minor' => 31_000, 'currency' => 'HUF', 'gateway_reference' => 'pi_kesz',
        'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('gateway_accounts')->where('provider', 'stripe')->update([
        'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
    ]);
    Http::fake();

    $healed = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($healed->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid');

    Http::assertNothingSent();
});

it('az első terhelés előbb létrehozza a szolgáltatói ügyfelet, és azt idézi — a mi azonosítónkat soha (HUMAN-QUEUE #119)', function () {
    // A second customer, billed the same way, with NO provider customer on
    // file — the one in `beforeEach` has one, and a link cannot be deleted
    // by the application role.
    $versionId = (string) DB::table('subscriptions')->value('plan_version_id');
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $customer = untaxed_customer(app(Customers::class)->create('Második Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $versionId, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:06:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());
    $documentId = (string) DB::table('billing_documents')->where('customer_id', $customer)->value('id');
    app(BillingDocuments::class)->finalize($documentId);
    $method = $this->payments->storePaymentMethod($customer, 'pm_masodik', 'visa', '4242');

    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(stripe_body('payment_intent_succeeded'))]);

    $this->payments->payDocument($documentId, $method->id);

    $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();

    expect($requests[0]->url())->toEndWith('/v1/customers')
        ->and($requests[0]['metadata']['ventpay_customer'])->toBe($customer)
        ->and($requests[1]->url())->toEndWith('/v1/payment_intents')
        ->and($requests[1]['customer'])->toBe(stripe_body('customer_created')['id'])
        ->and($requests[1]->body())->not->toContain($customer)
        ->and(DB::table('gateway_customers')->where('customer_id', $customer)->value('gateway_reference'))->toBe(stripe_body('customer_created')['id']);
});

it('az ÚTON LÉVŐ pénz a processing fizetés — a requires_action nem az (#67)', function () {
    $intent = stripe_body('payment_intent_requires_action');
    Http::fake(['api.stripe.com/*' => Http::response($intent)]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction)
        ->and($this->payments->documentsWithMoneyInFlight([$this->documentId]))->toBe([]);

    DB::table('payments')->where('id', $payment->id)->update(['state' => 'processing']);

    expect($this->payments->documentsWithMoneyInFlight([$this->documentId, (string) Str::uuid()]))->toBe([$this->documentId])
        ->and($this->payments->documentsWithMoneyInFlight([]))->toBe([]);
});

it('a LEÍRT követelésre befutó pénz megtérülésként könyvelődik — egyszer, és az ÁFA-visszafordítás már nem éri (#91)', function () {
    $intent = stripe_body('payment_intent_requires_action');
    $reference = (string) $intent['id'];

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push($intent)
        ->whenEmpty(Http::response(['status' => 'succeeded'] + $intent)),
    ]);

    $this->payments->payDocument($this->documentId, $this->method->id);
    $row = DB::table('billing_documents')->where('id', $this->documentId)->first();

    // Leírva a 3DS alatt, az ÁFA még NEM visszafordítva.
    DB::table('billing_documents')->where('id', $this->documentId)->update(['status' => 'uncollectible', 'written_off_at' => now()]);

    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);
    $this->payments->syncFromProvider($reference, GatewayObjectKind::PaymentIntent);

    $events = DB::table('outbox_events')->where('name', 'billing_document.recovered')->get();
    $payload = json_decode((string) $events[0]->payload, true);
    $after = DB::table('billing_documents')->where('id', $this->documentId)->first();

    expect($events)->toHaveCount(1)
        ->and(DB::table('billing_document_recoveries')->count())->toBe(1)
        ->and($payload['ledger_recovered_net_minor'] + $payload['ledger_receivable_tax_minor'])->toBe((int) $row->total_minor)
        ->and($payload['ledger_receivable_tax_minor'])->toBe((int) $row->tax_minor)
        ->and($payload['ledger_restored_tax_minor'])->toBe(0)
        ->and((int) $after->recovered_minor)->toBe((int) $row->total_minor)
        ->and((int) $after->recovered_tax_minor)->toBe((int) $row->tax_minor);

    // A megtérült adót visszafordítani alulbevallás lenne: nincs mit.
    expect(fn () => app(BillingDocuments::class)->reverseVat($this->documentId, 'próba', 'Könyvelő Kata'))
        ->toThrow(InvalidArgumentException::class, 'no VAT left to reverse');
});

it('gatewayváltás után a Stripe-on mentett kártya a Stripe-on terhelődik és ott térül vissza (tulajdonosi döntés, 2026-11-01)', function () {
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'elavon', 'active' => true,
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(stripe_body('payment_intent_succeeded'))]);
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Succeeded);

    Http::fake(['api.stripe.com/v1/refunds' => Http::response(stripe_body('refund_succeeded'))]);
    $refund = $this->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'requested_by_customer', 'ticket-elavon');

    expect($refund->state->value)->toBe('succeeded');
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'api.stripe.com/v1/refunds'));
});

it('a leállító kapcsoló a TERHELŐ gateway fiókját nézi, nem az aktívat', function () {
    $elavon = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $elavon, 'tenant_id' => $this->tenant->id, 'provider' => 'elavon', 'active' => true,
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // the active gateway stopped: a Stripe card still renews on Stripe
    DB::table('gateway_accounts')->where('id', $elavon)->update(['new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid()]);
    Http::fake(['api.stripe.com/v1/payment_intents' => Http::response(stripe_body('payment_intent_succeeded'))]);

    expect($this->payments->payDocument($this->documentId, $this->method->id)->state)->toBe(PaymentState::Succeeded);
});

it('a Stripe leállítva, az Elavon aktív: a Stripe-kártya nem terhelődik', function () {
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'elavon', 'active' => true,
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('gateway_accounts')->where('provider', 'stripe')->update(['new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid()]);
    Http::fake();

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))->toThrow(GatewayTakesNoNewCharges::class);
    Http::assertNothingSent();
});

it('a dunning-létra tart, ha a bérlő BÁRMELY terhelő gatewayje le van állítva — a régi kártyák gatewayje is', function () {
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'elavon', 'active' => true,
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect($this->payments->takesNewCharges())->toBeTrue();

    // the old Stripe account, still holding this tenant's saved card, is switched off
    app(GatewayAccountSwitch::class)->stopNewCharges(
        (string) DB::table('gateway_accounts')->where('provider', 'stripe')->value('id'), 'kivezetés',
    );

    expect($this->payments->takesNewCharges())->toBeFalse()
        ->and($this->payments->takesNewCharges('elavon'))->toBeTrue()
        // a sale on the Stripe card is refused; one on an Elavon card would not be
        ->and($this->payments->takesNewChargesOn($this->method->id))->toBeFalse()
        ->and(app(GatewayStopHistory::class)->intervals())->toHaveCount(1);

    // once no usable card is left there, a stop on it no longer holds anybody
    DB::table('payment_methods')->update(['detached_at' => now(), 'detached_reason' => 'teszt']);
    expect($this->payments->takesNewCharges())->toBeTrue()
        ->and(app(GatewayStopHistory::class)->intervals())->toBe([]);
});

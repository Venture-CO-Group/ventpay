<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\NoMandate;
use App\Modules\Payments\Domain\Payment\PaymentNotSettled;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundReferenceReused;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->payments = app(Payments::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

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

    // A futás vázlatot állít ki; a véglegesítés fagyasztja be az összegeket.
    // Beszedni csak kiállított bizonylatra lehet — egy még mozgó összegre
    // terhelni annyi, mint olyat kérni, amit a bizonylat sosem mondott.
    app(BillingDocuments::class)->finalize($this->documentId);

    // A Null driver: a `PAYMENTS_LIVE` hamis, tehát a rendszer MA ezen fut.
    $this->method = $this->payments->storePaymentMethod(
        $this->customer,
        gatewayToken: 'pm_teszt',
        brand: 'visa',
        lastFour: '4242',
    );
});

afterEach(fn () => Carbon::setTestNow());

it('a nyitott bizonylatból fizetési kísérlet lesz, és rendezésre kerül', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Succeeded)
        ->and($payment->amount->amountMinor)->toBe(31_000)
        ->and($payment->settledAt)->not->toBeNull();

    // Egy kísérlet, a saját idempotencia-kulcsával.
    expect(DB::table('payment_attempts')->where('payment_id', $payment->id)->count())->toBe(1);
});

it('a HELYESBÍTETT bizonylatból a MARADÉKOT szedi be, nem az eredetit', function () {
    // A második reviewer harmadik blokkolója. A `DocumentRef` nem hordozta a
    // helyesbített összeget, tehát a `Payments` nem is tudhatta: egy nyitott
    // bizonylaton kiadott 5 000-es helyesbítő után a következő behajtás a
    // TELJES 31 000-et vette volna le — olyan pénzt, amiről már kiadtunk egy
    // jóváírást. Ez nem könyvelési kérdés, hanem vevőpénz.
    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Reklamáció',
        'k-reklamacio',
    );

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->amount->amountMinor)->toBe(26_000);
});

it('a TELJESEN helyesbített bizonylatból nincs mit beszedni', function () {
    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(31_000, new Currency('HUF', 0)),
        'Elállás',
        'k-elallas',
    );

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        // HUMAN-QUEUE #65: a teljes helyesbítés `credited` végállapotba viszi,
        // és a beszedés már az állapotnál megáll — a lényeg ugyanaz: nincs
        // terhelés, nincs fizetési sor.
        ->toThrow(InvalidArgumentException::class, 'is credited');

    expect(DB::table('payments')->count())->toBe(0);
});

/**
 * A HUMAN-QUEUE #65 előtti állapot: nyitott bizonylat, amit helyesbítők
 * teljesen kivezettek. A migráció ezeket nem írja át, tehát a régi ágnak
 * továbbra is dolgoznia kell rajtuk.
 */
it('a RÉGI, nyitva maradt teljesen helyesbített bizonylatból sincs mit beszedni', function () {
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'credited_total_minor' => DB::raw('total_minor'),
        'credited_tax_minor' => DB::raw('tax_minor'),
    ]);

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(InvalidArgumentException::class, 'Nothing is outstanding');

    expect(DB::table('payments')->count())->toBe(0);
});

it('a MEGÉRKEZETT pénz, ami több a kintlévőségnél, RIADÓT ad', function () {
    // A harmadik review-kör S-g-je, és a legfontosabb a három közül: az
    // `exceeds_outstanding` elutasítás azt az ágat őrzi, ahol NEM TÖRTÉNIK
    // SEMMI (egy úton lévő fizetést visszaadunk). A `recordSettlement()`-nek
    // viszont három hívója van, és egyik sem nézte a kintlévőséget — tehát a
    // 3DS-t befejező vevő kifizeti a teljes számlát egy részleges helyesbítő
    // után, a követelés negatívba fordul, és nincs 2400-as visszajáró arra,
    // ami tényleg jár neki. Riadó sem szólt, mert az a MÁSIK ágon volt.
    //
    // Itt a „rendezve nálunk, kifizetetlen ott" állapotot állítjuk elő — pont
    // az, amit a gyógyító ág kezel —, és a helyesbítés után a gyógyítás
    // futtatja a rendezést.
    $paymentId = (string) Str::uuid();

    DB::table('payments')->insert([
        'id' => $paymentId,
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $this->documentId,
        'customer_id' => $this->customer,
        'payment_method_id' => $this->method->id,
        'state' => 'succeeded',
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'gateway_reference' => 'pi_kesz',
        'settled_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(5_000, new Currency('HUF', 0)),
        'Reklamáció',
        'k-megerkezett',
    );

    // A gyógyító ág: a fizetés rendezve, a bizonylat nem kifizetett.
    $this->payments->payDocument($this->documentId, $this->method->id);

    $alarm = DB::table('outbox_events')->where('name', 'payment.money_exceeds_outstanding')->first();

    expect($alarm)->not->toBeNull('A megérkezett többlet nyom nélkül maradt.');

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $alarm->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['amount_minor'])->toBe(31_000)
        ->and($payload['outstanding_minor'])->toBe(26_000);

    // És a bizonylat attól még kifizetett lesz: a pénz a miénk, a kérdés csak
    // az, hogy mit adunk vissza belőle — és arról ember dönt.
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('paid');

    // A riadó EGYSZERI voltát és a rendes visszatérítés csendjét NEM itt
    // mérjük: a `recordSettlement()` ismételt belépése nem a `payDocument()`-ből
    // jön — ott a gyógyító ág egy `paid` bizonylatnál már nem fut —, hanem egy
    // visszajátszott szolgáltatói értesítésből. A `ScaAndMitTest` két tesztje
    // az az út. (Az első alakom itt állította mindkettőt, és a reviewer
    // mutációi túlélték: a teszt zöld volt, mert a mért sor le sem futott.)
});

it('ugyanaz a fizetés kétszer indítva egyszer terhel', function () {
    // Specifikáció 12.4. A második hívás a MEGLÉVŐ fizetést adja vissza, nem
    // nyit másodikat — és a szolgáltató felé sem megy második hívás.
    $first = $this->payments->payDocument($this->documentId, $this->method->id);
    $second = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($second->id)->toBe($first->id)
        ->and(DB::table('payments')->count())->toBe(1)
        ->and(DB::table('payment_attempts')->count())->toBe(1);
});

it('a rendezett fizetés a bizonylatot kifizetettre állítja', function () {
    $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('paid');
});

it('a rendezés eseményt tesz az outboxra és auditsort hagy', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('resource_type', 'payment')
            ->where('resource_id', $payment->id)->count())->toBeGreaterThan(0);
});

it('mandátum nélkül nincs off-session terhelés', function () {
    // Specifikáció 12.3: mandátum nélkül a MIT vitatható, és a vita a
    // szolgáltatónál a mi pénzünkbe kerül. Az elutasítás minden írás előtt.
    expect(fn () => $this->payments->chargeOffSession($this->documentId, $this->method->id))
        ->toThrow(NoMandate::class);

    expect(DB::table('payments')->count())->toBe(0);
});

it('a mandátumra hivatkozva viszont megy a megújítás', function () {
    $this->payments->acceptMandate(
        $this->method->id,
        textVersion: 'v1',
        text: 'Hozzájárulok a jövőbeli terhelésekhez.',
        countryCode: 'HU',
    );

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Succeeded);

    /** @var object{off_session: bool} $attempt */
    $attempt = DB::table('payment_attempts')->where('payment_id', $payment->id)->first();

    expect($attempt->off_session)->toBeTrue();
});

it('a mandátum nyers IP-t nem tárol, csak országot', function () {
    $mandate = $this->payments->acceptMandate(
        $this->method->id,
        textVersion: 'v1',
        text: 'Hozzájárulok.',
        countryCode: 'HU',
    );

    /** @var object $row */
    $row = DB::table('mandates')->where('id', $mandate->id)->first();

    expect($row->accepted_country)->toBe('HU')
        ->and((array) $row)->not->toHaveKey('ip_address');
});

it('a megterhelendő kártya kibocsátó országa bizonyítékként olvasható; értelmetlen kódot nem tárol (#107 a)', function () {
    $customer = (string) DB::table('payment_methods')->where('id', $this->method->id)->value('customer_id');

    $issued = $this->payments->storePaymentMethod($customer, 'pm_country_de', 'visa', '4242', cardCountry: 'DE');
    $this->payments->acceptMandate($issued->id, textVersion: 'v1', text: 'Hozzájárulok.');
    $junk = $this->payments->storePaymentMethod($customer, 'pm_country_junk', 'visa', '1111', cardCountry: 'Germany');

    expect(DB::table('payment_methods')->where('id', $junk->id)->value('card_country'))->toBeNull();

    $usable = $this->payments->usablePaymentMethodFor($customer);
    $expected = DB::table('payment_methods')->where('id', $usable)->value('card_country');

    expect($this->payments->paymentMethodCountryFor($customer))->toBe($expected === null ? null : (string) $expected);
});

it('kártya nélküli ügyfélnél nincs kártyaország', function () {
    expect($this->payments->paymentMethodCountryFor((string) Str::uuid()))->toBeNull();
});

it('a visszatérítés nem haladhatja meg a fizetést', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    expect(fn () => $this->payments->refund($payment->id, Money::of(31_001, $huf), 'requested_by_customer', 'ticket-1'))
        ->toThrow(RefundTooLarge::class);

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a részleges visszatérítések ÖSSZEGE sem haladhatja meg a fizetést', function () {
    // Egy-egy visszatérítés külön-külön belefér, együtt nem. Ha csak
    // egyenként néznénk, három részlet kifizetné a kétszeresét.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund($payment->id, Money::of(20_000, $huf), 'requested_by_customer', 'ticket-1');

    expect(fn () => $this->payments->refund($payment->id, Money::of(20_000, $huf), 'requested_by_customer', 'ticket-2'))
        ->toThrow(RefundTooLarge::class);

    expect((int) DB::table('refunds')->sum('amount_minor'))->toBe(20_000);
});

it('a teljes visszatérítés eseményt tesz az outboxra', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $refund = $this->payments->refund($payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-1');

    expect($refund->amount->amountMinor)->toBe(31_000)
        ->and(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(1);
});

it('nem rendezett fizetést nem lehet visszatéríteni', function () {
    // Nincs mit visszaadni, és a szolgáltató felé küldve a kérés hibát adna,
    // amit senki nem tudna értelmezni.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    DB::table('payments')->where('id', $payment->id)->update(['state' => 'processing', 'settled_at' => null]);

    expect(fn () => $this->payments->refund($payment->id, Money::of(100, new Currency('HUF', 0)), 'x', 'ticket-1'))
        ->toThrow(PaymentNotSettled::class);
});

it('a lezárt bizonylatot nem fizeti ki másodszor', function () {
    $this->payments->payDocument($this->documentId, $this->method->id);

    // A dokumentum `paid`; egy újabb fizetési kísérlet ugyanazt a rendezett
    // fizetést adja vissza, nem nyit újat.
    $again = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($again->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('payments')->count())->toBe(1);
});

it('vázlat bizonylatra nem lehet beszedni', function () {
    // A vázlat összegei még mozoghatnak — az M3 adósort ír bele. Egy még mozgó
    // összegre terhelni annyi, mint olyat kérni a vevőtől, amit a bizonylat
    // sosem mondott. Az elutasítás minden írás előtt.
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $draft = (string) DB::table('billing_documents')
        ->where('status', 'draft')->value('id');

    expect($draft)->not->toBeEmpty();

    expect(fn () => $this->payments->payDocument($draft, $this->method->id))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('payments')->where('billing_document_id', $draft)->count())->toBe(0);
});

it('sztornózott bizonylatra sem', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $second = (string) DB::table('billing_documents')->where('status', 'draft')->value('id');
    app(BillingDocuments::class)->finalize($second);
    app(BillingDocuments::class)->void($second, 'hibás kiállítás');

    expect(fn () => $this->payments->payDocument($second, $this->method->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a visszatérítés kulcsa a BELSŐ műveletből jön, nem véletlenszám', function () {
    // Specifikáció 12.4 és a 3. tiltás. Véletlen kulccsal ugyanaz a
    // visszatérítés kétszer kérve két kulcsot küld, a szolgáltató nem
    // deduplikál, és a pénz kétszer megy vissza.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $refund = $this->payments->refund($payment->id, Money::of(10_000, $huf), 'requested_by_customer', 'ticket-1');

    /** @var object{idempotency_key: string, ordinal: int} $row */
    $row = DB::table('refunds')->where('id', $refund->id)->first();

    expect($row->idempotency_key)->toBe('refund:'.$payment->id.':ticket-1')
        ->and((int) $row->ordinal)->toBe(1);

    // Másik hivatkozás, másik visszatérítés.
    $second = $this->payments->refund($payment->id, Money::of(5_000, $huf), 'requested_by_customer', 'ticket-2');

    expect(DB::table('refunds')->where('id', $second->id)->value('idempotency_key'))
        ->toBe('refund:'.$payment->id.':ticket-2');

    // UGYANAZ a hivatkozás viszont ugyanazt a visszatérítést adja vissza —
    // nem küld második kérést, és nem nyit második sort.
    $repeat = $this->payments->refund($payment->id, Money::of(10_000, $huf), 'requested_by_customer', 'ticket-1');

    expect($repeat->id)->toBe($refund->id)
        ->and(DB::table('refunds')->count())->toBe(2)
        ->and((int) DB::table('refunds')->sum('amount_minor'))->toBe(15_000);
});

it('a bukott visszatérítés NEM ad payment.refunded eseményt', function () {
    // A ledger ebből 31 000 Ft ellentételezést könyvelne olyan pénzre, ami
    // soha nem ment vissza.
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_x', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 3_100_000, 'currency' => 'huf',
        ]),
        'api.stripe.com/v1/refunds' => Http::response([
            'error' => ['type' => 'invalid_request_error', 'code' => 'charge_already_refunded'],
        ], 400),
    ]);

    $method = $this->payments->storePaymentMethod($this->customer, 'pm_stripe', 'visa', '4242');
    $payment = $this->payments->payDocument($this->documentId, $method->id);

    $refund = $this->payments->refund($payment->id, Money::of(10_000, new Currency('HUF', 0)), 'duplicate', 'ticket-1');

    expect($refund->state)->toBe(PaymentState::Failed)
        // A leképzett kód, nem egy konstans: egy megfojtott és egy már
        // visszatérített kérés között csak így lehet különbséget tenni.
        ->and($refund->failureCode)->toBe('request_rejected');

    expect(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'payment.refund_failed')->count())->toBe(1);
});

it('az elvesztett vita összegét nem lehet MÉG egyszer visszatéríteni', function () {
    // A pénz már elment a kártyatársaságon át. Rátéríteni annyi, mint
    // ugyanazt az összeget kétszer visszaadni.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $dispute = $this->payments->openDispute(
        $payment->id, 'dp_probe',
        DisputeState::NeedsResponse,
        Money::of(31_000, $huf),
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(fn () => $this->payments->refund($payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-1'))
        ->toThrow(RefundTooLarge::class);

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a félbeszakadt rendezés a következő hívásnál befejeződik', function () {
    // A legdrágább csendes állapot: a pénz nálunk, a bizonylat örökre nyitva,
    // és a dunning olyan vevőt zaklat, aki fizetett. Enélkül nincs is kiút —
    // minden későbbi hívás ugyanezt a sort adja vissza, anélkül hogy újra
    // megpróbálná.
    $interrupted = false;

    DB::beforeExecuting(function (string $query) use (&$interrupted): void {
        if ($interrupted || ! str_contains($query, 'update "billing_documents" set "status"')) {
            return;
        }

        $interrupted = true;

        throw new RuntimeException('a rendezés közben elszállt a kapcsolat');
    });

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(RuntimeException::class);

    expect($interrupted)->toBeTrue();

    // A fizetés rendezve, a bizonylat még nyitva: pontosan a megszakadt
    // rendezés hagyta állapot.
    $payment = DB::table('payments')->first();

    expect($payment->state)->toBe('succeeded')
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('open');

    // A következő hívás befejezi — és nem küld második terhelést.
    $healed = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($healed->id)->toBe((string) $payment->id)
        ->and(DB::table('payment_attempts')->count())->toBe(1)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('paid')
        ->and(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1);
});

it('a rendezés eseménye egyszer megy ki, akárhányszor fejezik be', function () {
    // Ugyanaz a fizetés megerősítve a hívásból ÉS majd egy webhookból (M2.3):
    // kétszer kihirdetve a ledger kétszer könyveli a pénzt.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    $this->payments->payDocument($this->documentId, $this->method->id);
    $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1)
        ->and($payment->state->isSettled())->toBeTrue();
});

it('ugyanaz a hivatkozás MÁS összeggel ütközés, nem néma no-op', function () {
    // A hivatkozás attól teszi biztonságossá a kétszeri hívást, hogy EGY
    // műveletet jelent. Más összeggel újrahasználva a régi sort adná vissza:
    // a hívó `RefundRef`-et kap, és elhiszi, hogy húszezer ment vissza, pedig
    // ezer — kivétel nélkül, esemény nélkül, pénzmozgás nélkül.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund($payment->id, Money::of(1_000, $huf), 'duplicate', 'ticket-1');

    expect(fn () => $this->payments->refund($payment->id, Money::of(20_000, $huf), 'duplicate', 'ticket-1'))
        ->toThrow(RefundReferenceReused::class);

    expect((int) DB::table('refunds')->sum('amount_minor'))->toBe(1_000);
});

it('élő vita mellett nem megy ki a teljes visszatérítés', function () {
    // A `needs_response`-tól az acquirer már elvitte a pénzt — ezt a
    // `DisputeState::isWithheld()` ki is mondja. Csak a lezárult vitákat
    // számolva a visszatérítés ugyanazt az összeget küldi vissza másodszor,
    // egy másik úton.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->openDispute(
        $payment->id, 'dp_elo',
        DisputeState::NeedsResponse,
        Money::of(31_000, $huf),
    );

    expect(fn () => $this->payments->refund($payment->id, Money::of(31_000, $huf), 'duplicate', 'ticket-1'))
        ->toThrow(RefundTooLarge::class);

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a szolgáltató ellentmondása tartós nyomot hagy, nem csak stack trace-t', function () {
    // A legsúlyosabb pénzügyi tény, amit ez a rendszer megtudhat: a
    // szolgáltató mást csinált, mint amit kértünk. Enélkül az egyetlen nyoma
    // egy kivétel volt, a sor pedig `processing`-ben maradt — és ugyanazzal a
    // hivatkozással újrahívva soha többé nem kérdez rá senki.
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha', 'created_at' => now(), 'updated_at' => now(),
    ]);

    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::response([
            'id' => 'pi_x', 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => 3_100_000, 'currency' => 'huf',
        ]),
        // 9 900 000 fillér = 99 000 Ft, egy 10 000 Ft-os kérésre.
        'api.stripe.com/v1/refunds' => Http::response([
            'id' => 're_x', 'object' => 'refund', 'status' => 'succeeded',
            'amount' => 9_900_000, 'currency' => 'huf',
        ]),
    ]);

    $method = $this->payments->storePaymentMethod($this->customer, 'pm_stripe', 'visa', '4242');
    $payment = $this->payments->payDocument($this->documentId, $method->id);

    expect(fn () => $this->payments->refund(
        $payment->id, Money::of(10_000, new Currency('HUF', 0)), 'duplicate', 'ticket-1'
    ))->toThrow(GatewayContradiction::class);

    expect(DB::table('outbox_events')->where('name', 'payment.refund_contradicted')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'payment.refund_contradicted')->count())->toBe(1);

    // A sor `processing` marad: a plafon zárva, a pénz nem megy ki másodszor.
    expect(DB::table('refunds')->where('state', 'processing')->count())->toBe(1);
});

it('a visszatérítés indoka kódolt, nem szabad szöveg', function () {
    // A Stripe metaadatába, az auditba és az outboxra egyaránt eljut. Szabad
    // szöveg bármelyik úton a HUMAN-QUEUE #10 szivárgása — a mellette álló
    // hivatkozás pontosan ezért van ellenőrizve.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    foreach (['A vevő telefonált.', 'Duplicate', '', str_repeat('x', 41)] as $bad) {
        expect(fn () => $this->payments->refund($payment->id, Money::of(100, $huf), $bad, 'ticket-1'))
            ->toThrow(InvalidArgumentException::class);
    }

    expect(DB::table('refunds')->count())->toBe(0);
});

it('ugyanazt a tokent kétszer tárolva egy fizetési mód lesz', function () {
    // A hívó egy hosztolt elem visszahívása, ami újrapróbál.
    $first = $this->payments->storePaymentMethod($this->customer, 'pm_ismetelt', 'visa', '4242');
    $second = $this->payments->storePaymentMethod($this->customer, 'pm_ismetelt', 'visa', '4242');

    expect($second->id)->toBe($first->id)
        ->and(DB::table('payment_methods')->where('gateway_token', 'pm_ismetelt')->count())->toBe(1);
});

it('a kétszer leválasztott kártya nem hiba', function () {
    // Egy újrapróbált job pontosan ezt teszi, és a második szolgáltatói hívás
    // egy már nem létező objektumról adna hibát.
    $this->payments->detachPaymentMethod($this->method->id, 'customer_request');
    $this->payments->detachPaymentMethod($this->method->id, 'customer_request');

    expect(DB::table('payment_methods')->where('id', $this->method->id)->value('detached_reason'))
        ->toBe('customer_request');
});

it('a szolgáltatói hivatkozás nélküli fizetés lemondásához nem kell a szolgáltató', function () {
    // Egy fizetés, ami soha nem jutott el a szolgáltatóig — nincs mit
    // lemondatni vele.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    DB::table('payments')->where('id', $payment->id)->update([
        'state' => 'requires_payment_method',
        'gateway_reference' => null,
        'settled_at' => null,
    ]);

    $canceled = $this->payments->cancel($payment->id, 'nem jutott el sehová');

    expect($canceled->state)->toBe(PaymentState::Canceled)
        ->and(DB::table('outbox_events')->where('name', 'payment.canceled')->count())->toBe(1);
});

it('az off-session fizetés újrapróbálásához is mandátum kell', function () {
    // A megújítás másik kártyával is megújítás: a hozzájárulás arra a kártyára
    // szól, amivel terhelünk.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    DB::table('payments')->where('id', $payment->id)->update([
        'state' => 'requires_payment_method',
        'settled_at' => null,
    ]);

    $other = $this->payments->storePaymentMethod($this->customer, 'pm_masik', 'mastercard', '5555');

    expect(fn () => $this->payments->retryWith($payment->id, $other->id))
        ->toThrow(NoMandate::class);

    // Mandátummal viszont megy.
    $this->payments->acceptMandate($other->id, 'v1', 'Hozzájárulok.', 'HU');

    $retried = $this->payments->retryWith($payment->id, $other->id);

    expect($retried->state)->toBe(PaymentState::Succeeded)
        ->and($retried->mandateId)->not->toBeNull();
});

/*
 * A két verseny-ág — a részleges indexre futó második fizetés és a második
 * visszatérítés — tesztje szándékosan hiányzik.
 *
 * Mindkét beszúrás savepointon fut (különben egy egyediségi ütközés Postgresben
 * az egész befoglaló tranzakciót megmérgezné, és a győztest kereső lekérdezés
 * „current transaction is aborted"-dal dőlne). Emiatt viszont egy egy szálon
 * beékelt ütköző sor ugyanazzal a savepointtal gördül vissza, amit provokálni
 * akar: a teszt nem a versenyt mérné, hanem a saját beékelését.
 *
 * Amit mérni lehet, az mérve van: maga a részleges index és az
 * `(tenant_id, idempotency_key)` egyediség a `PaymentTablesTest`-ben. A
 * vesztes ágának viselkedése két valódi munkamenetet kíván — ezt itt kimondjuk,
 * nem megjátsszuk.
 */

it('nem létező azonosítóra mindenhol ugyanaz a válasz: nincs ilyen ebben a bérlőben', function () {
    // Másik bérlő fizetése is „nem létező": a lekérdezés RLS mögött fut, tehát
    // a válasz nem árulja el, hogy létezik-e máshol. Ez a spec 21.3 IDOR-védelme
    // — a létezés ténye is információ.
    $missing = (string) Str::uuid();

    expect(fn () => $this->payments->find($missing))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->payments->payDocument($this->documentId, $missing))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->payments->acceptMandate($missing, 'v1', 'x', 'HU'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->payments->advanceDispute(
            $missing, DisputeState::Lost
        ))->toThrow(InvalidArgumentException::class);
});

it('más devizájú visszatérítést nem fogad el', function () {
    // A minor unitok devizák között nem cserélhetők: 31 000 „EUR" egy forintos
    // fizetésen három nagyságrend.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect(fn () => $this->payments->refund(
        $payment->id, Money::of(100, new Currency('EUR', 2)), 'duplicate', 'ticket-1'
    ))->toThrow(InvalidArgumentException::class);

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a használható fizetési mód a LEGUTÓBB hozzáadott, nem leválasztott', function () {
    // Az M4.2 dunningja ezt kérdezi minden ütemezett kísérlet előtt. A
    // „használható" ennek a modulnak a szava: egy leválasztott sor megmarad az
    // auditnak, de soha többé nem terhelhető — és ha ezt a hívó döntené el a
    // táblából, egyszer elfelejtené.
    // Saját ügyfél: a beforeEach már tárolt egy kártyát, és ez a teszt a
    // SORRENDRŐL szól, nem arról, hány kártya van a rendszerben.
    $customer = untaxed_customer(app(Customers::class)->create('Sorrend Ügyfél')->id);

    $first = $this->payments->storePaymentMethod($customer, 'pm_first', 'visa', '4242');
    $this->payments->acceptMandate($first->id, 'v1', 'Hozzájárulok.', 'HU');

    expect($this->payments->usablePaymentMethodFor($customer))->toBe($first->id);

    $second = $this->payments->storePaymentMethod($customer, 'pm_second', 'visa', '1111');
    $this->payments->acceptMandate($second->id, 'v1', 'Hozzájárulok.', 'HU');

    expect($this->payments->usablePaymentMethodFor($customer))->toBe($second->id);
});

it('a LEVÁLASZTOTT fizetési mód nem használható — akkor sem, ha ő a legújabb', function () {
    $customer = untaxed_customer(app(Customers::class)->create('Leválasztott Ügyfél')->id);
    $method = $this->payments->storePaymentMethod($customer, 'pm_only', 'visa', '4242');
    $this->payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');

    $this->payments->detachPaymentMethod($method->id, 'card_stolen');

    // Nem üres string, nem a régi: NINCS mivel fizetni. A dunning ezt
    // kihagyott kísérletként kezeli, nem elutasításként.
    expect($this->payments->usablePaymentMethodFor($customer))->toBeNull();
});

it('MANDÁTUM nélkül a kártya nem használható háttérterhelésre', function () {
    // Off-session terhelés mandátum nélkül nem indítható. A dunning ezt így
    // kihagyott kísérletnek látja és az ügyfélre vár — ahelyett, hogy a
    // szolgáltató elutasításaként számolná el, ami a mi hibánk lenne az ő
    // rovására.
    $customer = untaxed_customer(app(Customers::class)->create('Mandátum Nélküli')->id);
    $this->payments->storePaymentMethod($customer, 'pm_nomandate', 'visa', '4242');

    expect($this->payments->usablePaymentMethodFor($customer))->toBeNull();
});

it('a VISSZAVONT mandátumú kártya sem használható', function () {
    $customer = untaxed_customer(app(Customers::class)->create('Visszavont Mandátum')->id);
    $method = $this->payments->storePaymentMethod($customer, 'pm_revoked', 'visa', '4242');
    $mandate = $this->payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');

    DB::table('mandates')->where('id', $mandate->id)->update(['revoked_at' => now()]);

    expect($this->payments->usablePaymentMethodFor($customer))->toBeNull();
});

it('másik ügyfél kártyája nem használható erre az ügyfélre', function () {
    $this->payments->storePaymentMethod($this->customer, 'pm_mine', 'visa', '4242');

    $other = app(Customers::class)->create('Másik Ügyfél')->id;

    expect($this->payments->usablePaymentMethodFor($other))->toBeNull();
});

it('a kártyák sorrendje a BESZÚRÁSI sorrend, nem az időbélyeg', function () {
    // Ez az a teszt, amiért a `sequence` oszlop létezik. A tesztkészlet órája
    // fagyasztott, tehát a két kártya `created_at`-je bitre azonos — és
    // időbélyeg szerint rendezve a válasz az, amelyiket a tervező előbb
    // elérte. A korábbi tesztem emiatt holtversenyben, szerencséből volt zöld.
    $customer = app(Customers::class)->create('Sorszám Ügyfél')->id;

    $first = $this->payments->storePaymentMethod($customer, 'pm_seq_1', 'visa', '4242');
    $this->payments->acceptMandate($first->id, 'v1', 'Hozzájárulok.', 'HU');

    $second = $this->payments->storePaymentMethod($customer, 'pm_seq_2', 'visa', '1111');
    $this->payments->acceptMandate($second->id, 'v1', 'Hozzájárulok.', 'HU');

    $timestamps = DB::table('payment_methods')
        ->where('customer_id', $customer)
        ->pluck('created_at')
        ->unique();

    // A teszt csak akkor bizonyít, ha a két időbélyeg tényleg azonos.
    expect($timestamps)->toHaveCount(1)
        ->and($this->payments->usablePaymentMethodFor($customer))->toBe($second->id);
});

it('a LEVÁLASZTÁS önmagában is kizárja a kártyát', function () {
    // A korábbi leválasztás-tesztem a mandátum-szűrő miatt volt zöld: a
    // `detachPaymentMethod` a mandátumot is visszavonja, tehát két ok esett
    // egybe. Itt a mandátum ÉLŐ marad, és csak a leválasztás dönt.
    $customer = app(Customers::class)->create('Csak Leválasztva')->id;
    $method = $this->payments->storePaymentMethod($customer, 'pm_detach_only', 'visa', '4242');
    $mandate = $this->payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');

    DB::table('payment_methods')->where('id', $method->id)->update(['detached_at' => now()]);

    expect(DB::table('mandates')->where('id', $mandate->id)->value('revoked_at'))->toBeNull()
        ->and($this->payments->usablePaymentMethodFor($customer))->toBeNull();
});

it('latestOffSessionFor: a dokumentum legújabb, egy pillanat óta KÉRDEZETT off-session fizetését adja — a régebbit és az ügyfél saját fizetését nem', function () {
    $insert = function (string $state, Carbon $at, ?string $code = null): string {
        $id = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $id,
            'tenant_id' => $this->tenant->id,
            'billing_document_id' => $this->documentId,
            'customer_id' => $this->customer,
            'payment_method_id' => $this->method->id,
            'state' => $state,
            'amount_minor' => 31_000,
            'currency' => 'HUF',
            'failure_code' => $code,
            'created_at' => $at,
            'updated_at' => $at,
        ]);

        return $id;
    };

    $attempt = function (string $paymentId, int $ordinal, bool $offSession, Carbon $at): void {
        DB::table('payment_attempts')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'payment_id' => $paymentId,
            'ordinal' => $ordinal,
            'idempotency_key' => 'payment:'.$paymentId.':'.$ordinal,
            'off_session' => $offSession,
            'state' => 'failed',
            'attempted_at' => $at,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    };

    $old = $insert('failed', now()->subHours(5), 'insufficient_funds');
    $attempt($old, 1, true, now()->subHours(5));

    // A payment opened five hours ago and RETRIED an hour ago: the question
    // to the card is recent, whatever the row's own age.
    $retried = $insert('requires_payment_method', now()->subHours(5), 'card_declined');
    $attempt($retried, 1, true, now()->subHours(5));
    $attempt($retried, 2, true, now()->subHour());

    // The customer's own payment on the portal, newer still: NOT a dunning
    // charge, and must not be taken for one.
    $portal = $insert('failed', now()->subMinutes(30), 'card_declined');
    $attempt($portal, 1, false, now()->subMinutes(30));

    $payments = app(Payments::class);

    expect($payments->latestOffSessionFor($this->documentId, now()->subHours(2))?->id)->toBe($retried)
        ->and($payments->latestOffSessionFor($this->documentId, now()->subMinutes(10)))->toBeNull();
});

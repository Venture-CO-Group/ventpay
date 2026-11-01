<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Dunning\Application\RunDunning;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 15.1–15.2: az ütemezett kísérletek és az entitlement-lépcső.
 *
 * A lépcső a packet lelke: a nulladik napon teljes hozzáférés, a tizennegyediken
 * írás nélkül, a harmincadikon visszavonva. A fokozatosság nem kedvesség —
 * az azonnal kizárt ügyfél nem jön vissza, a végtelen türelem pedig ingyen
 * szolgáltatás.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T08:00:00+02:00'));

    config()->set('ventpay.dunning.schedule_days', [1, 3]);
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    // Nyitott, tehát véglegesített: a séma a kettőt együtt kényszeríti ki, és
    // helyesen — egy „nyitott" bizonylat véglegesítés nélkül olyan követelés,
    // amit soha senki nem állított ki.
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'status' => 'open',
        'finalized_at' => now(),
        // ÖSSZEGEKKEL, és ez nem díszítés. A létra mostantól azt kérdezi, hogy
        // TARTOZIK-E MÉG valamivel a bizonylat, nem azt, hogy milyen a
        // státusza — egy nulla végösszegű bizonylat pedig semmivel nem
        // tartozik, tehát nincs mit behajtani rajta. A korábbi fixtúra
        // nullákon állt, ami egy behajtási teszthez amúgy is fikció volt.
        'subtotal_minor' => 10_000,
        'tax_minor' => 2_700,
        'total_minor' => 12_700,
    ]);

    $this->customerId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('customer_id');
    $this->subscriptionId = (string) DB::table('billing_documents')->where('id', $this->documentId)->value('subscription_id');

    $this->methodId = (string) Str::uuid();
    DB::table('payment_methods')->insert([
        'id' => $this->methodId,
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customerId,
        'gateway_token' => 'pm_'.Str::random(8),
        'provider' => 'null',
        'brand' => 'visa',
        'last_four' => '4242',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

afterEach(function () {
    Carbon::setTestNow();
    Mockery::close();
});

/**
 * Saját néven, nem `huf()`: a Pest minden tesztfájlt EGY folyamatba tölt,
 * tehát egy globális függvény ütközik a `MoneyTest` sajátjával, és a készlet
 * FATÁLIS hibával áll meg — nem egy piros teszttel. A repó máshol is kimondja
 * ezt a szabályt; nekem most kellett megtanulnom.
 */
function dunning_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function dunning_start(string $documentId, string $customerId, string $code = 'insufficient_funds'): void
{
    Event::dispatch(new OutboxEvent('payment.failed', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $documentId,
        'customer_id' => $customerId,
        'failure_code' => $code,
    ], (string) Str::uuid(), test()->tenant->id));
}

function fake_payments(callable $onCharge): void
{
    // A kísérlet kimenetele a lényeg, tehát a hívás MINDEN argumentuma
    // számít: egy rossz aláírás miatt eldobott kivétel „sikertelen
    // kísérletként" jelenne meg, és a teszt a rossz dolgot mérné.
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('chargeOffSession')->andReturnUsing($onCharge);
    $payments->shouldReceive('detachPaymentMethod')->andReturnNull();
    $payments->shouldReceive('latestOffSessionFor')->andReturnNull()->byDefault();
    $payments->shouldReceive('takesNewCharges')->andReturnTrue()->byDefault();
    $payments->shouldReceive('documentsWithMoneyInFlight')->andReturn([])->byDefault();
    // A fizethető mód kérdése mostantól a Payments dolga — a dunning nem
    // olvassa a tábláját. A teszt ugyanazt adja, amit a valódi: a nem
    // leválasztott, legutóbb hozzáadott kártyát.
    $payments->shouldReceive('usablePaymentMethodFor')->andReturnUsing(
        fn (string $customerId): ?string => DB::table('payment_methods')
            ->where('customer_id', $customerId)
            ->whereNull('detached_at')
            ->orderByDesc('created_at')
            ->value('id')
    );

    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);
}

function charged(string $state): PaymentRef
{
    // A „failed_*" alakok ugyanaz a bukott fizetés, más hibakóddal — a
    // kísérlet kimenetelét a KÓD dönti el, nem az állapot.
    $failureCode = match ($state) {
        'failed' => 'insufficient_funds',
        'failed_stolen' => 'card_stolen',
        'failed_unmapped' => 'card_velocity_exceeded',
        default => null,
    };

    $state = str_starts_with($state, 'failed') ? 'failed' : $state;

    return new PaymentRef(
        id: (string) Str::uuid(),
        billingDocumentId: 'bd',
        customerId: 'c',
        state: PaymentState::from($state),
        amount: Money::of(12_700, new Currency('HUF', 0)),
        failureCode: $failureCode,
    );
}

it('az ESEDÉKES folyamatot megpróbálja, és a kísérletet feljegyzi', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1);

    /** @var object{attempt: int, outcome: string} $attempt */
    $attempt = DB::table('dunning_attempts')->first();

    expect((int) $attempt->attempt)->toBe(1)
        ->and($attempt->outcome)->toBe('succeeded')
        ->and(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('a NEM esedékes folyamathoz nem nyúl', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    // Még aznap: a következő kísérlet holnap van.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0)
        ->and(DB::table('dunning_attempts')->count())->toBe(0);
});

it('a sikertelen kísérlet után a KÖVETKEZŐ van ütemezve', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{state: string, attempts: int, next_attempt_at: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(1)
        ->and(Carbon::parse($process->next_attempt_at)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-05-07');
});

it('az ütemterv VÉGÉN kimerül — hangosan, nem csendben', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    Carbon::setTestNow(Carbon::parse('2026-05-07T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('state'))->toBe('exhausted')
        ->and(DB::table('outbox_events')->where('name', 'dunning.exhausted')->count())->toBe(1);
});

it('az ELŐFIZETÉS a lépcső szerint lép — nem azonnal, és nem soha', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    // A nulladik napon: past_due, teljes hozzáférés.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    // A tizennegyediken: unpaid — az adat elérhető, az írás tiltva.
    Carbon::setTestNow(Carbon::parse('2026-05-18T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('unpaid');

    // A harmincadikon: visszavonva.
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('canceled');
});

it('a lemondáskor a bizonylat BEHAJTHATATLAN — és ezt a ledger is megkapja', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->first();

    expect($event)->not->toBeNull();

    $payload = json_decode((string) $event->payload, true);

    // A leképzésnek ÁFA-bontás kell: enélkül a ledgeren akadna el.
    expect($payload['billing_document_id'])->toBe($this->documentId)
        ->and($payload)->toHaveKeys(['total_minor', 'tax_minor', 'currency']);
});

it('a KIFIZETETT bizonylat nem lép a lépcsőn', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => (string) Str::uuid(),
        'billing_document_id' => $this->documentId,
        'amount_minor' => 12_700,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('active');
});

it('fizetési mód nélkül a kísérlet KIHAGYVA, nem sikertelen', function () {
    // A kettő különbözik: a „nincs mivel fizetni" nem a kártya elutasítása, és
    // nem is fogyaszthatja el az ütemtervet úgy, mintha megpróbáltuk volna.
    fake_payments(fn (): PaymentRef => charged('succeeded'));

    dunning_start($this->documentId, $this->customerId);
    DB::table('payment_methods')->where('id', $this->methodId)->update(['detached_at' => now()]);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_attempts')->value('outcome'))->toBe('skipped')
        ->and(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer');
});

it('a KIMARADT futás nem hasal el — lépcsőzik, nem ugrik', function () {
    // Az `active → unpaid` átmenet nem létezik az állapotgépben. A lépcső
    // eddig ráparancsolta a célállapotot, és az első ütköző sor kivétele
    // kidobta az EGÉSZ tenant futását: akinek vissza kellett volna venni a
    // hozzáférését, megtartotta, és senki nem szólt.
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    // Két hétig nem futott semmi. Az előfizetés még aktív.
    DB::table('subscriptions')->where('id', $this->subscriptionId)->update(['state' => 'active']);

    Carbon::setTestNow(Carbon::parse('2026-05-18T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    // Egy lépés, nem ugrás: a fokozatosság az, ahogy a vevőnek elmondjuk, mi
    // történik. A következő futás viszi tovább.
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('unpaid');
});

it('a PRÓBAIDŐS előfizetés nem állítja meg a futást', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);
    DB::table('subscriptions')->where('id', $this->subscriptionId)->update(['state' => 'trialing']);

    // A `trialing → past_due` sem létezik. Egy próbaidős, aki nem fizetett,
    // nem adós — de a futásnak ettől még végig kell mennie.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('trialing');
});

it('EGY beragadt ügyfél nem állítja meg a többit', function () {
    // Ez a sugárzási kör: egyetlen ütköző állapot minden más ügyfél lépcsőjét
    // megállította, óránként, örökre.
    fake_payments(fn (): PaymentRef => charged('failed'));

    $secondDocument = $this->createBillingDocument($this->tenant->id, 'HUF');
    DB::table('billing_documents')->where('id', $secondDocument)->update([
        'status' => 'open',
        'finalized_at' => now(),
        // Összegekkel, mint a `beforeEach` bizonylata: a létra azt kérdezi,
        // tartozik-e még valamivel, és egy nulla végösszegű bizonylat nem.
        'subtotal_minor' => 10_000,
        'tax_minor' => 2_700,
        'total_minor' => 12_700,
    ]);
    $secondCustomer = (string) DB::table('billing_documents')->where('id', $secondDocument)->value('customer_id');
    $secondSubscription = (string) DB::table('billing_documents')->where('id', $secondDocument)->value('subscription_id');

    dunning_start($this->documentId, $this->customerId);
    dunning_start($secondDocument, $secondCustomer);

    // Az első ügyfél a modul SAJÁT útján kerül szünetre. Nyers UPDATE-tel
    // előállítható lenne a sor, de nem az állapot: egy halasztott kényszer
    // eseménysort követel minden állapotváltáshoz, és az commitkor robban —
    // megmérgezve az egész tranzakciót, vagyis pont azt a hibaképet gyártva,
    // amit ez a teszt mérni akar.
    app(Subscriptions::class)->transition($this->subscriptionId, SubscriptionState::Paused, 'teszt: szünet');

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('paused')
        // A második ügyfél viszont lépett.
        ->and(DB::table('subscriptions')->where('id', $secondSubscription)->value('state'))->toBe('past_due');
});

it('a mi hibánk NEM a szolgáltató elutasítása — a kísérlet halasztódik', function () {
    // Egy időtúllépés eddig `unknown` hibakódként landolt, az pedig végleges:
    // a folyamat lezárult, a maradék három kísérlet sosem futott, értesítés
    // nem ment, és a lépcső a harmincadik napon leírta azt a tartozást, amit
    // egyszer sem próbáltunk beszedni.
    $calls = 0;
    fake_payments(function () use (&$calls): PaymentRef {
        $calls++;

        if ($calls === 1) {
            throw new RuntimeException('cURL error 28: timeout');
        }

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{state: string, attempts: int} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('active')
        // A kártyától nem kérdeztünk semmit, tehát a vevő kísérlete megvan.
        ->and((int) $process->attempts)->toBe(0)
        ->and(DB::table('dunning_attempts')->value('outcome'))->toBe('deferred');

    // És a halasztás után tényleg újra próbálkozik.
    Carbon::setTestNow(Carbon::parse('2026-05-05T13:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('a KIHAGYOTT kísérlet nem éget el egy fokot az ütemtervből', function () {
    fake_payments(fn (): PaymentRef => charged('succeeded'));

    dunning_start($this->documentId, $this->customerId);
    DB::table('payment_methods')->where('id', $this->methodId)->update(['detached_at' => now()]);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    // A vevő négy helyett nem hármat kap: a kártya hiánya nem az ő kísérlete.
    expect((int) DB::table('dunning_processes')->value('attempts'))->toBe(0);
});

it('a bizonylat a leíráskor UNCOLLECTIBLE lesz — nem marad nyitva', function () {
    // Enélkül a ledger szerint a tartozás leírva, a Billing szerint nyitva és
    // behajtható — és egy már leírt követelésre később érvényesen indítható
    // terhelés.
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    foreach (['2026-05-18T11:00:00+02:00', '2026-06-03T11:00:00+02:00'] as $moment) {
        Carbon::setTestNow(Carbon::parse($moment));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('uncollectible');
});

it('a TELJESEN HELYESBÍTETT bizonylat kiszáll a behajtásból — nem mondja le az előfizetést', function () {
    // A második reviewer új blokkolója, végig reprodukálva. A javítókör
    // megtiltotta a teljesen helyesbített bizonylat leírását — helyesen, mert
    // nincs mit ráfordításba vinni —, csak épp SEMMI MÁS nem zárta le: a
    // helyesbítő szándékosan nem mozdítja a státuszt, tehát a bizonylat
    // `open` maradt, és a létra csak a `paid`/`void`/`uncollectible` hármat
    // ismerte lezártként.
    //
    // A következmény nem könyvelési: a létra végigsétált a fokozatokon és
    // LEMONDTA A VEVŐ ELŐFIZETÉSÉT egy olyan számla miatt, amiből nem
    // tartozott semmivel — miközben a leírás minden órában elhasalt, és minden
    // órában `Log::error`-t írt egy bizonylatról, amivel nincs baj.
    //
    // A kérdés, amit a létra feltesz, mostantól az, amit tényleg ért alatta:
    // tartozik-e még valamivel.
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);

    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(12_700, new Currency('HUF', 0)),
        'Teljes helyesbítő',
        'k-teljes',
    );

    foreach ([
        '2026-05-18T11:00:00+02:00',
        '2026-06-03T11:00:00+02:00',
        '2026-06-20T11:00:00+02:00',
    ] as $moment) {
        Carbon::setTestNow(Carbon::parse($moment));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    // Az előfizetés ÉL. Ez az állítás a tét.
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))
        ->not->toBe(SubscriptionState::Canceled->value);

    // A bizonylat nem lett leírva — nincs mit ráfordításba vinni. A saját
    // végállapotában áll (HUMAN-QUEUE #65), nem `uncollectible`-ben.
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('credited')
        ->and(DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->count())->toBe(0);

    // És a folyamat lezárult, a MAGA okával. A `stopped` itt a helyes állapot —
    // ugyanaz, amit egy sztornózott vagy leírt bizonylat kap —, de az OK
    // számít: `document_credited`, nem `deferred_exhausted`. Az utóbbi az,
    // amit a reviewer reprodukált: tizenkét halasztás után a folyamat megállt
    // egy `Log::error`-ral, ami azt üzente az üzemeltetésnek, hogy javítsák meg
    // a deploymentet, miközben semmi nem romlott el.
    //
    // És nem `recovered`: a helyesbítő nem visszaszerzett pénz, egy
    // `dunning.recovered`-re épülő behajtási arány pedig annak számolná.
    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    expect($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('document_credited')
        ->and($process->ended_at)->not->toBeNull();
});

/**
 * A HUMAN-QUEUE #65 előtti állapot: nyitott bizonylat, amit helyesbítők
 * teljesen kivezettek. A migráció ezeket nem írja át, tehát a régi ágnak
 * továbbra is dolgoznia kell rajtuk.
 */
it('a RÉGI, nyitva maradt teljesen helyesbített bizonylat is kiszáll a behajtásból', function () {
    // A kísérlet-ág (`RunDunning`: open és nulla kintlévőség) a TERHELÉS
    // ELŐTT zár. Ezt a terhelések száma méri: a létra saját lezárása
    // ugyanarra az okra jutna, és egymagában zölden hagyná az ág törlését.
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    dunning_start($this->documentId, $this->customerId);
    $charges = 0;

    // Helyesbítő-sor is kell: a lezárás oka abból tudja, hogy helyesbítés
    // volt, nem csak nulla kintlévőség.
    app(BillingDocuments::class)->credit($this->documentId, Money::of(1, new Currency('HUF', 0)), 'Részben', 'k-resz');
    DB::table('billing_documents')->where('id', $this->documentId)->update([
        'credited_total_minor' => DB::raw('total_minor'),
        'credited_tax_minor' => DB::raw('tax_minor'),
    ]);

    foreach ([
        '2026-05-18T11:00:00+02:00',
        '2026-06-03T11:00:00+02:00',
        '2026-06-20T11:00:00+02:00',
    ] as $moment) {
        Carbon::setTestNow(Carbon::parse($moment));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))
        ->not->toBe(SubscriptionState::Canceled->value)
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open')
        ->and($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('document_credited')
        ->and($charges)->toBe(0);
});

it('a RÉSZLEGES helyesbítő és egy úton lévő fizetés ütközése NEM „elromlottunk”', function () {
    // A harmadik review-kör blokkolója, és pont abból, amivel a B4-et zártam.
    // Részleges helyesbítőnél a kintlévőség POZITÍV marad, tehát a folyamat
    // végigmegy a terhelésig — ott a `collect()` az úton lévő fizetés miatt
    // elutasít, és a `catch (Throwable)` ezt „a mi oldalunk elromlott"-ként
    // könyvelte el. Tizenkét halasztás, tizenkét azonos riadósor, majd
    // `deferred_exhausted` és egy `Log::error`, ami azt mondja az
    // üzemeltetésnek, hogy javítsa meg a deploymentet — miközben semmi nem
    // romlott el, csak egy embernek kell döntenie.
    //
    // A kivétel mostantól SAJÁT TÍPUS, a létra megkülönbözteti, és a kísérlet
    // KIHAGYOTT: senki kártyáját nem kérdeztük meg, tehát nem ég el egy fok,
    // és a valódi maradék behajtható marad, amint valaki feloldja az ütközést.
    fake_payments(function (): PaymentRef {
        throw PaymentExceedsOutstanding::of('pay-1', test()->documentId, dunning_huf(12_700), dunning_huf(7_700));
    });

    dunning_start($this->documentId, $this->customerId);

    foreach ([
        '2026-05-05T11:00:00+02:00',
        '2026-05-08T11:00:00+02:00',
        '2026-05-18T11:00:00+02:00',
    ] as $moment) {
        Carbon::setTestNow(Carbon::parse($moment));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    // Nem halasztás, tehát nem is „a mi oldalunk kimerült".
    expect($process->ended_reason)->not->toBe('deferred_exhausted');

    $attempts = DB::table('dunning_attempts')
        ->where('dunning_process_id', $process->id)
        ->pluck('outcome')
        ->unique()
        ->values()
        ->all();

    expect($attempts)->toBe(['conflicted']);

    // A riadó maga a `Payments` dolga, és ott is van mérve: ez a teszt a
    // `Payments`-t kicserélte, tehát a valódi `collect()` le sem fut benne.
    // Amit itt mérni lehet és kell, az a LÉTRA viselkedése.
});

it('a KIHAGYOTT ütközés nem éget el egy fokot az ütemtervből', function () {
    // A `skipped` párja: az ütemterv érintetlen marad, tehát az ütközés
    // feloldása után a behajtás ott folytatódik, ahol tartott.
    fake_payments(function (): PaymentRef {
        throw PaymentExceedsOutstanding::of('pay-1', test()->documentId, dunning_huf(12_700), dunning_huf(7_700));
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    // Nulla elégetett fok — és a folyamat AKTÍV marad. Ez a `skipped`-től
    // való eltérés lényege: parkolva a vevőn soha nem ébredne fel (az
    // `awaiting_customer` → `active` átmenetet kizárólag egy új
    // `payment.failed` váltja ki, egy fizetés lemondása pedig nem ad ilyet),
    // tehát a még fennálló valódi tartozást soha többé nem kérnénk.
    expect((int) $process->attempts)->toBe(0)
        ->and($process->state)->toBe('active')
        ->and($process->next_attempt_at)->not->toBeNull();
});

it('az ÜTKÖZÉSRŐL a VEVŐ nem kap értesítést — nem az ő dolga', function () {
    // A negyedik review-kör blokkolója. A `skipped` kimenet ebben a táblában
    // NEM semleges: a saját ága parkolja a folyamatot a vevőn, e-mailt küld
    // neki, és kibocsátja a `dunning.customer_action_required` KÉZBESÍTHETŐ
    // `/v1` webhookot `failure_code: no_payment_method` értékkel.
    //
    // Egy helyesbítő-ütközésnél a vevő kártyája tökéletes. MI állítottunk ki
    // helyesbítőt, miközben az ő fizetése úton volt — tehát neki nincs
    // teendője, nekünk van. A `skipped` újrahasználata azt üzente volna, hogy
    // javítsa meg azt, amivel semmi baj, és egy hamis hibakódot vitt volna át
    // a bizalmi határon, ahol egy fogyasztó app képernyőt épít belőle.
    fake_payments(function (): PaymentRef {
        throw PaymentExceedsOutstanding::of('pay-1', test()->documentId, dunning_huf(12_700), dunning_huf(7_700));
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('outbox_events')->where('name', 'dunning.customer_action_required')->count())
        ->toBe(0, 'A vevő értesítést kapott egy ütközésről, amiről nem ő tehet.');
});

it('a FEL NEM OLDOTT ütközés nem pörög örökre — saját okkal áll meg', function () {
    // Az `active` maradás párja: korlát nélkül óránként új sort írna egy
    // táblába, amiből semmi nem törli — pont az, amit a `deferred` ága a saját
    // kommentjében kimond. A korlát ugyanaz, az OK viszont nem: nem
    // `deferred_exhausted` („javítsd meg a deploymentet"), hanem
    // `conflict_unresolved` („valaki oldja fel").
    config()->set('ventpay.dunning.max_conflicts', 2);
    config()->set('ventpay.dunning.conflict_retry_seconds', 1);

    fake_payments(function (): PaymentRef {
        throw PaymentExceedsOutstanding::of('pay-1', test()->documentId, dunning_huf(12_700), dunning_huf(7_700));
    });

    dunning_start($this->documentId, $this->customerId);

    foreach (range(0, 4) as $minute) {
        Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00')->addMinutes($minute));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    expect($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('conflict_unresolved');
});

it('a LEZÁRT folyamatokra a létra NEM dolgozik feleslegesen', function () {
    // A létra a `stopped` és `exhausted` folyamatokat is végigjárja — ott a
    // JOGOSULTSÁGI lépcsőnek dolga van, ami a chase vége után is fut. A
    // lezárás meghívása viszont rájuk két üres lekérdezés passzonként: a
    // repository az első sorában kilép, és a `whySettled()` közben elolvas egy
    // bizonylatot egy argumentumhoz, amit senki nem használ.
    //
    // A reviewer mérte: öt lezárt folyamatnál 22 lekérdezés passzonként a 12
    // helyett. Ötezer történelmi folyamatnál óránként tízezer felesleges
    // lekérdezés — és a `laravel-module.md` erre ki van mondva: „N+1 tilos;
    // ahol számít, query-count assert." Itt számít, és most a mérőszám is
    // megvan hozzá.
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);

    // A folyamat lezárása a modul saját útján: a bizonylatot sztornózzuk.
    app(BillingDocuments::class)->void($this->documentId, 'teszt');

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('state'))->toBe('stopped');

    // A második passz már EGY lezárt folyamatot talál. Innen minden
    // lekérdezés, ami a lezárásra megy, tiszta veszteség.
    $queries = 0;
    DB::listen(function () use (&$queries): void {
        $queries++;
    });

    Carbon::setTestNow(Carbon::parse('2026-05-05T12:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    // A szám maga nem szent — a határ az, hogy egy LEZÁRT folyamat ne kerüljön
    // semmibe. Az őr nélkül ez a passz kettővel többet futtat.
    // TÍZ a mai szám (KILENC volt a #95 (e) előtt, plusz EGY: a
    // `GatewayStopHistory::intervals()` lekérdezés, amit a `walkTheLadder()`
    // a passz elején PONTOSAN EGYSZER futtat — nem folyamatonként, tehát nem
    // N+1 —, hogy a leállított idő kiessen minden folyamat napjainak
    // számításából). A küszöb szorosan a mai érték fölött áll, mert egy laza
    // küszöb pont azt engedné vissza, amit mérni akar — az első alakom 12-t
    // mondott, és a mutáció zölden átsétált rajta.
    //
    // TIZENEGY 2026-10-15 óta: a #105 (a) vitatartásainak EGY lekérdezése
    // passzonként (`DisputeHolds::expire()`), szintén nem folyamatonként.
    //
    // Ha egy jövőbeli változás jogosan visz többet, az ezt a sort is átírja,
    // és akkor valaki elolvassa. Ez a szándék.
    // +1 (2026-11-01): a bérlő aktív gatewayje egy lekérdezés passzonként
    // (`GatewayProviders::active()`, a bérlőnként választható gateway) —
    // passzonként, nem folyamatonként.
    expect($queries)->toBeLessThanOrEqual(12, "Egy LEZÁRT folyamatot tartalmazó passz {$queries} lekérdezést futtatott.");
});

it('a VEVŐRE VÁRÓ folyamat is lezárul, ha a bizonylat már nem tartozik', function () {
    // A harmadik kör S-h-ja. Az `attempt()` új kilépője csak AKTÍV és esedékes
    // folyamatokat ér el; egy `authentication_required` hibával induló
    // folyamat `awaiting_customer`-be kerül, `next_attempt_at` nélkül — azt a
    // létra soha nem hívja meg. Teljes helyesbítő után a bizonylat rendben
    // volt, az előfizetés élt, de a FOLYAMAT örökre nyitva maradt, és ott lett
    // volna minden „nyitott behajtási folyamat" riportban.
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId, 'authentication_required');

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->value('state'))
        ->toBe('awaiting_customer');

    app(BillingDocuments::class)->credit(
        $this->documentId,
        Money::of(12_700, new Currency('HUF', 0)),
        'Teljes helyesbítő',
        'k-varakozo',
    );

    Carbon::setTestNow(Carbon::parse('2026-05-18T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $process = DB::table('dunning_processes')->where('billing_document_id', $this->documentId)->first();

    expect($process->state)->toBe('stopped')
        ->and($process->ended_reason)->toBe('document_credited')
        ->and($process->ended_at)->not->toBeNull();
});

it('a NULLA VÉGÖSSZEGŰ bizonylat lezárása nem nevezi helyesbítésnek', function () {
    // A száz százalékos kupon. Semmivel nem tartozik — tehát a létra jogosan
    // lép ki —, de az OK számít: a `document_credited` egy olyan bizonylat
    // auditnyomába írná, hogy valaki helyesbítette, amit soha senki nem
    // helyesbített. A harmadik reviewer mérte, hogy a megkülönböztetést semmi
    // nem fogja.
    // Saját bizonylat, nullákkal: a `beforeEach`-é már véglegesített, és a
    // fagyasztó trigger — helyesen — nem engedi az összegeit elmozdítani.
    $zeroDocument = $this->createBillingDocument($this->tenant->id, 'HUF');
    DB::table('billing_documents')->where('id', $zeroDocument)->update([
        'status' => 'open',
        'finalized_at' => now(),
    ]);
    $zeroCustomer = (string) DB::table('billing_documents')->where('id', $zeroDocument)->value('customer_id');

    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($zeroDocument, $zeroCustomer);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $process = DB::table('dunning_processes')->where('billing_document_id', $zeroDocument)->first();

    expect($process->ended_reason)->toBe('document_nothing_outstanding');
});

it('a leírás pontosan EGYSZER történik, hányszor is fut a passz', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);

    foreach (['2026-05-18T11:00:00+02:00', '2026-06-03T11:00:00+02:00', '2026-06-04T11:00:00+02:00'] as $moment) {
        Carbon::setTestNow(Carbon::parse($moment));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    expect(DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->count())->toBe(1);
});

it('a menet közben LOPOTTNAK jelzett kártya megállítja az ütemtervet', function () {
    // A hibakód megváltozhat két kísérlet között: tegnap nem volt fedezet, ma
    // a kibocsátó lopottnak jelzi. Az ütemterv nem futhat tovább a tegnapi
    // besorolás alapján.
    $detached = [];

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('chargeOffSession')->andReturn(charged('failed_stolen'));
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn($this->methodId);
    $payments->shouldReceive('takesNewCharges')->andReturnTrue();
    $payments->shouldReceive('documentsWithMoneyInFlight')->andReturn([]);
    $payments->shouldReceive('find')->andReturn(new PaymentRef(
        id: (string) Str::uuid(),
        billingDocumentId: $this->documentId,
        customerId: $this->customerId,
        state: PaymentState::Failed,
        amount: Money::of(12_700, new Currency('HUF', 0)),
        paymentMethodId: $this->methodId,
    ));
    $payments->shouldReceive('detachPaymentMethod')->andReturnUsing(
        function (string $id, string $reason) use (&$detached): void {
            $detached[] = $reason;
        }
    );
    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    /** @var object{state: string, next_attempt_at: ?string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('stopped')
        ->and($process->next_attempt_at)->toBeNull()
        ->and($detached)->toBe(['card_stolen']);
});

it('a menet közbeni ISMERETLEN hibakód is megállít — nem próbál tovább', function () {
    // Nyitáskor az ismeretlen kód véglegesnek számít. Ha a futó ütemtervben
    // nem, akkor egy szolgáltatóoldali kódváltozás a tiltott retry útja.
    fake_payments(fn (): PaymentRef => charged('failed_unmapped'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('state'))->toBe('stopped');
});

it('BÁRMI menjen félre egy folyamatnál, a többi akkor is lefut', function () {
    // A szünetelő előfizetés esete nem elég: ott a lépcső szabályosan nem lép,
    // kivétel nélkül. Ez az a teszt, ami a valódi hibát méri — egy váratlan
    // kivétel egyetlen soron nem viheti magával a tenant összes ügyfelét.
    fake_payments(fn (): PaymentRef => charged('failed'));

    $secondDocument = $this->createBillingDocument($this->tenant->id, 'HUF');
    DB::table('billing_documents')->where('id', $secondDocument)->update([
        'status' => 'open',
        'finalized_at' => now(),
        // Összegekkel, mint a `beforeEach` bizonylata: a létra azt kérdezi,
        // tartozik-e még valamivel, és egy nulla végösszegű bizonylat nem.
        'subtotal_minor' => 10_000,
        'tax_minor' => 2_700,
        'total_minor' => 12_700,
    ]);
    $secondCustomer = (string) DB::table('billing_documents')->where('id', $secondDocument)->value('customer_id');
    $secondSubscription = (string) DB::table('billing_documents')->where('id', $secondDocument)->value('subscription_id');

    dunning_start($this->documentId, $this->customerId);
    dunning_start($secondDocument, $secondCustomer);

    // Az első előfizetés lekérdezése robban — mintha közben törölték volna, vagy
    // egy jövőbeli állapot olvasása hibázna.
    $real = app(Subscriptions::class);
    $broken = $this->subscriptionId;

    $subscriptions = Mockery::mock(Subscriptions::class);
    $subscriptions->shouldReceive('find')->andReturnUsing(
        fn (string $id): SubscriptionRef => $id === $broken
            ? throw new RuntimeException('váratlan hiba ezen az előfizetésen')
            : $real->find($id)
    );
    $subscriptions->shouldReceive('transition')->andReturnUsing(
        fn (string $id, SubscriptionState $to, string $reason): SubscriptionRef => $real->transition($id, $to, $reason)
    );
    app()->instance(Subscriptions::class, $subscriptions);

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $secondSubscription)->value('state'))->toBe('past_due');
});

it('az ÉRVÉNYTELENÍTETT bizonylatra nem indít terhelést', function () {
    // A bizonylatot a kísérlet és a futás között sztornózták. A terhelést a
    // Payments amúgy is elutasítaná — de a kivétel innen a mi hibánkként
    // kerülne be, félrevezető nyommal.
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('succeeded');
    });

    dunning_start($this->documentId, $this->customerId);

    app(BillingDocuments::class)->void($this->documentId, 'teszt: sztornó');

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0)
        // A folyamat lezárul, de NEM „recovered": senki nem fizetett, a számla
        // szűnt meg. Behajtási rátát erre építve minden ilyen eset felfelé
        // torzítana.
        ->and(DB::table('dunning_processes')->value('state'))->toBe('stopped')
        ->and(DB::table('dunning_processes')->value('ended_reason'))->toBe('document_void');
});

it('a HALASZTÁS nem tart örökké — a mi hibánk is véget ér valahol', function () {
    // Egy félrekonfigurált gateway-fiók óránként halasztana, az ütemterv
    // pozíciója befagyva a nullán: a folyamat örökre `active`, sosem merül ki,
    // sosem riaszt, és óránként ír egy sort egy olyan táblába, amiből az
    // alkalmazás nem tud törölni. Egy teljesen törött bérlő pontosan úgy
    // nézne ki, mint egy működő.
    config()->set('ventpay.dunning.max_deferrals', 3);
    config()->set('ventpay.dunning.deferred_retry_seconds', 60);

    fake_payments(fn (): PaymentRef => throw new RuntimeException('a gateway-fiók hibás'));

    dunning_start($this->documentId, $this->customerId);

    $moment = Carbon::parse('2026-05-05T11:00:00+02:00');

    foreach (range(1, 5) as $pass) {
        Carbon::setTestNow($moment->copy()->addMinutes($pass * 5));
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
    }

    /** @var object{state: string, ended_reason: string} $process */
    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('stopped')
        // A MI hibánk a mi nevünkön: egy „megállt folyamatok" riport erre azt
        // válaszolja, hogy nincs kit behajtani, a telepítést kell javítani.
        ->and($process->ended_reason)->toBe('deferred_exhausted')
        ->and(DB::table('dunning_attempts')->where('outcome', 'deferred')->count())->toBe(3);
});

it('a halasztás a KONFIGURÁLT idő múlva jön, nem azonnal', function () {
    // Enélkül a „halasztás" egy szoros hurok: a passz percenként futva
    // ugyanazt a törött utat próbálná, és a korlátot percek alatt elégetné.
    config()->set('ventpay.dunning.deferred_retry_seconds', 7_200);

    fake_payments(fn (): PaymentRef => throw new RuntimeException('időtúllépés'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $next = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    // Pillanatként összevetve, nem sztringként: a tárolt érték UTC-ben jön
    // vissza, és ugyanaz a pillanat két zónában két különböző szöveg.
    expect($next->equalTo(Carbon::parse('2026-05-05T13:00:00+02:00')))->toBeTrue();
});

it('a LÉPCSŐ napja a bérlő napja, nem az UTC-é', function () {
    // Budapesten 00:30-kor indult folyamat: a 14. tenant-nap még a 13. UTC-nap.
    // UTC-vel mérve az ügyfél egy NAPPAL korábban veszítené el az írásjogot.
    config()->set('ventpay.dunning.readonly_after_days', 14);

    fake_payments(fn (): PaymentRef => charged('failed'));

    Carbon::setTestNow(Carbon::parse('2026-05-04T00:30:00+02:00'));
    dunning_start($this->documentId, $this->customerId);

    // A 14. nap a bérlő naptárában: 2026-05-18. UTC szerint az indulás még
    // 2026-05-03, tehát UTC-vel már a 15. nap lenne — és a lépcső korábban
    // lépne.
    Carbon::setTestNow(Carbon::parse('2026-05-17T23:30:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    // A bérlő szerint ez még a 13. nap: past_due, nem unpaid.
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');
});

it('egy átfedő futás nem jut el a kártyáig — a pillanatot a terhelés ELŐTT foglalják le', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        // While the first pass is at the provider, a second one starts.
        if ($charges === 1) {
            app(RunDunning::class)->handle();
        }

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1)
        ->and(DB::table('dunning_attempts')->count())->toBe(1);
});

it('egy élő foglalás alatt a futás a folyamatot kihagyja', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    // Claimed ten minutes ago by a pass that is still at the provider.
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now()->subMinutes(10),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0)->and(DB::table('dunning_attempts')->count())->toBe(0);
});

it('ha egy futás a terhelés után, a rögzítés előtt halt meg, a lejárt foglalás után a megtörtént fizetést rögzíti — nem terhel újra', function () {
    $charges = 0;
    $earlier = charged('failed');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $claimedAt = now()->copy();

    // Asked about THIS document, since THE DEAD PASS'S claim — anything else
    // would miss its payment and ask the card again.
    $payments = app(Payments::class);
    $payments->shouldReceive('latestOffSessionFor')
        ->with($this->documentId, Mockery::on(fn ($since): bool => $since->equalTo($claimedAt)))
        ->andReturn($earlier);

    // The dead pass claimed at 11:00, charged, and never recorded. Three
    // hours later its lease has run out.
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => $claimedAt,
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);
    Carbon::setTestNow(Carbon::parse('2026-05-05T14:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $attempt = DB::table('dunning_attempts')->first();

    expect($charges)->toBe(0)
        ->and($attempt->payment_id)->toBe($earlier->id)
        ->and($attempt->outcome)->toBe('failed')
        ->and(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull();
});

it('a rögzítés a foglalást feloldja', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull()
        ->and(DB::table('dunning_processes')->value('attempt_claimed_for'))->toBeNull();
});

it('a halott futás SIKERES fizetését rögzíti — a folyamat visszaszerzett, a kártyát nem kérdezi újra', function () {
    $charges = 0;
    $earlier = charged('succeeded');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    app(Payments::class)->shouldReceive('latestOffSessionFor')->andReturn($earlier);

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);
    Carbon::setTestNow(Carbon::parse('2026-05-05T14:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $attempt = DB::table('dunning_attempts')->first();

    expect($charges)->toBe(0)
        ->and($attempt->payment_id)->toBe($earlier->id)
        ->and($attempt->outcome)->toBe('succeeded')
        ->and(DB::table('dunning_processes')->value('state'))->toBe('recovered');
});

it('lejárt foglalás, de a halott futás nem hagyott fizetést: terhelni KELL', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);
    Carbon::setTestNow(Carbon::parse('2026-05-05T14:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1);
});

it('egy MÁSIK pillanatra szóló, lejárt foglalás is elhagyott — a Payments-t megkérdezi, és ha nincs fizetés, terhel', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    // Asked, and nothing was paid since that old claim: the card is asked now.
    app(Payments::class)->shouldReceive('latestOffSessionFor')->once()->andReturnNull();

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now()->subDays(3),
        'attempt_claimed_for' => now()->subDays(3),
    ]);

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1);
});

it('a foglalás pontosan a lejárati időnél átvehető, egy másodperccel előtte nem', function () {
    config()->set('ventpay.dunning.claim_lease_seconds', 3_600);
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:59:59+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect($charges)->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-05-05T12:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect($charges)->toBe(1);
});

it('ha a terhelés előtti lépés kivételt dob, a foglalás nem ragad bent', function () {
    // Its own mock: the lookup BEFORE the charge fails.
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('usablePaymentMethodFor')->andThrow(new RuntimeException('directory down'));
    $payments->shouldNotReceive('chargeOffSession');
    app()->instance(Payments::class, $payments);
    app()->forgetInstance(DunningProcesses::class);

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    try {
        app(RunDunning::class)->handle();
    } catch (RuntimeException) {
    }

    expect(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull();
});

it('egy scheduledFor nélküli rögzítés (a felülbírálás útja) nem törli egy MÁSIK futás élő foglalását', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    $processId = (string) DB::table('dunning_processes')->value('id');
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    app(DunningProcesses::class)->recordAttempt($processId, 'deferred');

    expect(DB::table('dunning_processes')->value('attempt_claimed_at'))->not->toBeNull();
});

it('a lezárt folyamaton nem marad foglalás', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    app(DunningProcesses::class)->recordPayment($this->documentId);

    expect(DB::table('dunning_processes')->value('state'))->toBe('recovered')
        ->and(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull();
});

it('ha a relay a halott futás után elmozdította az időpontot, a lejárt foglalást akkor is elhagyottként kezeli, és a fizetést a foglalás SAJÁT pillanatára rögzíti', function () {
    $charges = 0;
    $earlier = charged('failed');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    app(Payments::class)->shouldReceive('latestOffSessionFor')->andReturn($earlier);

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $claimedFor = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    // The dead pass claimed T and charged; its payment.failed then reached
    // the listener, which moved next_attempt_at to tomorrow.
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => $claimedFor,
        // In UTC: a zoned Carbon is written as its wall clock into timestamptz.
        'next_attempt_at' => Carbon::parse('2026-05-06T10:00:00+02:00')->utc(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-05-06T10:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $attempt = DB::table('dunning_attempts')->first();

    expect($charges)->toBe(0)
        ->and($attempt->payment_id)->toBe($earlier->id)
        ->and(Carbon::parse((string) $attempt->scheduled_for)->equalTo($claimedFor))->toBeTrue()
        ->and((int) DB::table('dunning_processes')->value('attempts'))->toBe(1)
        ->and(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull();
});

it('egy függőben lévő (in-doubt) fizetés nem elégetett fok — halasztás, nem bukás', function () {
    fake_payments(fn (): PaymentRef => charged('processing'));

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_attempts')->value('outcome'))->toBe('deferred')
        ->and((int) DB::table('dunning_processes')->value('attempts'))->toBe(0)
        ->and(DB::table('dunning_processes')->value('state'))->toBe('active');
});

it('ha a halott futás fizetése függőben van, nem terhel és nem éget fokot', function () {
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    app(Payments::class)->shouldReceive('latestOffSessionFor')->andReturn(charged('unknown'));

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);
    Carbon::setTestNow(Carbon::parse('2026-05-05T14:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0)
        ->and(DB::table('dunning_attempts')->value('outcome'))->toBe('deferred')
        ->and((int) DB::table('dunning_processes')->value('attempts'))->toBe(0);
});

it('a túl rövidre állított foglalási idő alsó korlátot kap — egy elgépelés nem nyitja újra a versenyt', function () {
    config()->set('ventpay.dunning.claim_lease_seconds', 30);
    $charges = 0;
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:05:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(0);
});

it('ha a TERHELÉS UTÁN dob a rögzítés, a foglalás bent marad — a lejárat után a megtörtént fizetést rögzíti, nem kérdez újra', function () {
    $charges = 0;
    $first = charged('failed');
    fake_payments(function () use (&$charges, $first): PaymentRef {
        $charges++;

        return $charges === 1 ? $first : charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    // The recording after the charge fails once.
    $armed = true;
    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_starts_with($query->sql, 'insert into "dunning_attempts"')) {
            $armed = false;
            throw new RuntimeException('recording failed after the card was asked');
        }
    });

    try {
        app(RunDunning::class)->handle();
    } catch (RuntimeException) {
    }

    expect($charges)->toBe(1)
        ->and(DB::table('dunning_processes')->value('attempt_claimed_at'))->not->toBeNull();

    // The next hourly pass: the claim is still live — nothing happens.
    Carbon::setTestNow(Carbon::parse('2026-05-05T12:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect($charges)->toBe(1);

    // After the lease: the payment the card already answered is recorded.
    app(Payments::class)->shouldReceive('latestOffSessionFor')->andReturn($first);
    Carbon::setTestNow(Carbon::parse('2026-05-05T13:30:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1)
        ->and(DB::table('dunning_attempts')->value('payment_id'))->toBe($first->id);
});

it('egy késve dobó futás nem oldja fel egy MÁSIK futás azóta vett foglalását ugyanarra a pillanatra', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));

    $processId = (string) DB::table('dunning_processes')->value('id');
    $moment = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    // B claimed the moment now; A, which claimed it long ago, gives back ITS claim.
    DB::table('dunning_processes')->update(['attempt_claimed_at' => now(), 'attempt_claimed_for' => $moment]);
    app(DunningProcesses::class)->releaseClaim($processId, $moment, now()->subHours(3));

    expect(DB::table('dunning_processes')->value('attempt_claimed_at'))->not->toBeNull();
});

it('a halott futás LEMONDOTT fizetése nem kísérlet — a kártyát most kérdezi', function () {
    $charges = 0;
    $canceled = charged('canceled');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });
    app(Payments::class)->shouldReceive('latestOffSessionFor')->andReturn($canceled);

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);
    Carbon::setTestNow(Carbon::parse('2026-05-05T14:00:00+02:00'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect($charges)->toBe(1)
        ->and(DB::table('dunning_attempts')->where('payment_id', $canceled->id)->count())->toBe(0);
});

it('az ügyfélre várva parkoló folyamat nem tart foglalást — egy régi válasz nem rögzül és nem megy ki kétszer', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    DB::table('dunning_processes')->update([
        'attempt_claimed_at' => now(),
        'attempt_claimed_for' => DB::raw('next_attempt_at'),
    ]);

    // The claimed attempt's answer arrives through the listener: the card
    // needs the customer.
    dunning_start($this->documentId, $this->customerId, 'authentication_required');

    expect(DB::table('dunning_processes')->value('state'))->toBe('awaiting_customer')
        ->and(DB::table('dunning_processes')->value('attempt_claimed_at'))->toBeNull();
});

it('két egymást követő rögzítési hiba után is a halott futás fizetését találja — az átvétel nem sodorja el a kezdőpontot', function () {
    $charges = 0;
    $earlier = charged('failed');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $originAt = now()->copy();
    $originFor = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));

    // A: claimed at 11:00, charged, died.
    DB::table('dunning_processes')->update(['attempt_claimed_at' => $originAt, 'attempt_claimed_for' => $originFor]);

    // Every pass must ask Payments from A's claim, not from its own takeover.
    app(Payments::class)->shouldReceive('latestOffSessionFor')
        ->with($this->documentId, Mockery::on(fn ($since): bool => $since->equalTo($originAt)))
        ->andReturn($earlier);

    // B at 13:05 takes over, finds A's payment, and its recording fails.
    $armed = true;
    DB::listen(function ($query) use (&$armed): void {
        if ($armed && str_starts_with($query->sql, 'insert into "dunning_attempts"')) {
            $armed = false;
            throw new RuntimeException('recording failed');
        }
    });
    Carbon::setTestNow(Carbon::parse('2026-05-05T13:05:00+02:00'));

    try {
        app(RunDunning::class)->handle();
    } catch (RuntimeException) {
    }

    // C after B's lease: still A's payment, still for A's moment, no charge.
    Carbon::setTestNow(Carbon::parse('2026-05-05T15:10:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $attempt = DB::table('dunning_attempts')->first();

    expect($charges)->toBe(0)
        ->and($attempt->payment_id)->toBe($earlier->id)
        ->and(Carbon::parse((string) $attempt->scheduled_for)->equalTo($originFor))->toBeTrue();
});

it('ha az átvételnél maga a Payments-kérdés bukik, a foglalás és az eredete bent marad — a következő átvétel is a halott futás fizetését találja', function () {
    $charges = 0;
    $earlier = charged('failed');
    fake_payments(function () use (&$charges): PaymentRef {
        $charges++;

        return charged('failed');
    });

    dunning_start($this->documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $originAt = now()->copy();
    $originFor = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'));
    DB::table('dunning_processes')->update(['attempt_claimed_at' => $originAt, 'attempt_claimed_for' => $originFor]);

    // B: the lookup itself fails (the same outage that killed A).
    $calls = 0;
    app(Payments::class)->shouldReceive('latestOffSessionFor')
        ->with($this->documentId, Mockery::on(fn ($since): bool => $since->equalTo($originAt)))
        ->andReturnUsing(function () use (&$calls, $earlier): PaymentRef {
            if (++$calls === 1) {
                throw new RuntimeException('database hiccup');
            }

            return $earlier;
        });

    Carbon::setTestNow(Carbon::parse('2026-05-05T13:05:00+02:00'));

    try {
        app(RunDunning::class)->handle();
    } catch (RuntimeException) {
    }

    // C after B's lease.
    Carbon::setTestNow(Carbon::parse('2026-05-05T15:10:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $attempt = DB::table('dunning_attempts')->first();

    expect($charges)->toBe(0)
        ->and($attempt->payment_id)->toBe($earlier->id)
        ->and(Carbon::parse((string) $attempt->scheduled_for)->equalTo($originFor))->toBeTrue();
});

it('a fizetetlen TOKEN-bizonylatot a harmincadik napon érvényteleníti, nem írja le', function () {
    // 5.4-es döntés (M6.4b): a token-csomag fizetetlenül nem került a tárcába,
    // tehát az eladás nem történt meg — a leírás egy soha fel nem szabadított
    // kötelezettség ellen könyvelne veszteséget. A Billing a leírást token-
    // bizonylaton el is utasítja; ha ez az ág eltörne, a ciklus elnyelné, és a
    // bizonylat óránként egy naplósort hagyna, örökre nyitva.
    untaxed_customer($this->customerId);

    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', dunning_huf(50_000))->id);

    $tokenDocument = app(TokenPackageDocuments::class)
        ->open((string) Str::uuid(), $this->customerId, $package->id);
    app(BillingDocuments::class)->finalize($tokenDocument->id);

    fake_payments(fn (): PaymentRef => charged('failed'));
    dunning_start($tokenDocument->id, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('billing_documents')->where('id', $tokenDocument->id)->value('status'))->toBe('void')
        ->and(DB::table('outbox_events')->where('name', 'token_package.voided')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->count())->toBe(0);

    // A következő menet a folyamatot zárja, és nem próbálkozik újra.
    Carbon::setTestNow(Carbon::parse('2026-06-04T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('outbox_events')->where('name', 'token_package.voided')->count())->toBe(1)
        ->and(DB::table('dunning_processes')->where('billing_document_id', $tokenDocument->id)->value('state'))->not->toBe('active');
});

/**
 * Egy fizetetlen, véglegesített token-bizonylat, rajta egy adott állapotú
 * fizetéssel — a void előtti visszamondás bemenete.
 */
function unpaid_token_document_with_payment(string $customerId, string $methodId, string $state): array
{
    untaxed_customer($customerId);

    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create('ventsign', 'sig-'.Str::random(4), '100 aláírás', 100, null, 'standard', dunning_huf(50_000))->id);

    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id);
    app(BillingDocuments::class)->finalize($document->id);

    $paymentId = (string) Str::uuid();
    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => test()->tenant->id, 'billing_document_id' => $document->id,
        'customer_id' => $customerId, 'payment_method_id' => $methodId, 'state' => $state,
        'amount_minor' => 50_000, 'currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$document->id, $paymentId];
}

it('a token-bizonylat void-ja előtt a 3DS-re váró terhelést visszamondja', function () {
    [$documentId, $paymentId] = unpaid_token_document_with_payment($this->customerId, $this->methodId, 'requires_action');

    fake_payments(fn (): PaymentRef => charged('failed'));
    app(Payments::class)->shouldReceive('cancel')->once()->with($paymentId, 'dunning:unpaid_token_package')
        ->andReturn(new PaymentRef($paymentId, $documentId, $this->customerId, PaymentState::Canceled, dunning_huf(50_000)));

    dunning_start($documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe('void');
});

it('feldolgozás alatti vagy megerősítés közbeni terhelésnél NEM voidol — a következő menetre vár', function (string $state) {
    [$documentId] = unpaid_token_document_with_payment($this->customerId, $this->methodId, $state);

    fake_payments(fn (): PaymentRef => charged('failed'));
    app(Payments::class)->shouldNotReceive('cancel');

    dunning_start($documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'token_package.voided')->count())->toBe(0);
})->with(['processing', 'unknown', 'requires_confirmation']);

it('ha a visszamondás közben a vevő fizetett, nem voidol', function () {
    [$documentId, $paymentId] = unpaid_token_document_with_payment($this->customerId, $this->methodId, 'requires_action');

    fake_payments(fn (): PaymentRef => charged('failed'));
    app(Payments::class)->shouldReceive('cancel')->once()
        ->andReturn(new PaymentRef($paymentId, $documentId, $this->customerId, PaymentState::Succeeded, dunning_huf(50_000)));

    dunning_start($documentId, $this->customerId);
    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('outbox_events')->where('name', 'token_package.voided')->count())->toBe(0)
        ->and(DB::table('billing_documents')->where('id', $documentId)->value('status'))->not->toBe('void');
});

it('a LEÁLLÍTOTT gateway-fiók a behajtást SZÜNETELTETI — nem éget fokot, nem fogy ki, nem ír az ügyfélnek (HUMAN-QUEUE #71 b)', function () {
    fake_payments(fn (): PaymentRef => throw GatewayTakesNoNewCharges::for('stripe'));
    dunning_start($this->documentId, $this->customerId);

    // Tizenhárom menet — a halasztási plafon (12) fölött — hat óránként.
    $moment = Carbon::parse('2026-05-05T11:00:00+02:00');

    foreach (range(1, 13) as $pass) {
        Carbon::setTestNow($moment);
        $this->artisan('ventpay:run-dunning')->assertSuccessful();
        $moment = Carbon::parse((string) DB::table('dunning_processes')->value('next_attempt_at'))->addMinute();
    }

    $process = DB::table('dunning_processes')->first();

    expect($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(0)
        ->and(DB::table('dunning_attempts')->where('outcome', 'paused')->count())->toBeGreaterThanOrEqual(13)
        ->and(DB::table('dunning_attempts')->where('outcome', 'deferred')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'dunning.customer_action_required')->count())->toBe(0);
});

it('a LEÁLLÍTOTT gateway-fiók a jogosultsági LÉPCSŐT is megállítja — nincs felfüggesztés, megszüntetés, leírás (HUMAN-QUEUE #71 b)', function () {
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    fake_payments(fn (): PaymentRef => throw GatewayTakesNoNewCharges::for('stripe'));
    app(Payments::class)->shouldReceive('takesNewCharges')->andReturnFalse();

    Carbon::setTestNow(Carbon::parse('2026-05-04T11:00:00+02:00'));
    dunning_start($this->documentId, $this->customerId);

    // Negyven nap leállítás: a lépcső a 14. és a 30. napon lépne.
    Carbon::setTestNow(Carbon::parse('2026-06-13T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->not->toBeIn(['unpaid', 'canceled'])
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'like', '%written_off%')->count())->toBe(0);
});

it('a leállított idő kiesik a jogosultsági lépcső napjaiból — egy hosszú, már lezárult leállítás után az első menet nem lép egyből (HUMAN-QUEUE #95 e, tulajdonosi döntés 2026-10-01)', function () {
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $start = Carbon::parse('2026-05-04T11:00:00+02:00');
    Carbon::setTestNow($start);
    dunning_start($this->documentId, $this->customerId);

    // A gateway a folyamat 1. napján állt le és a 35. napon engedték vissza
    // — 34 nap leállás. `takesNewCharges()` az alapértelmezés szerint MÁR
    // igazat ad (`fake_payments()` saját alapértelmezése): a fiók ma, a
    // menet indulásakor, nincs leállítva — a leállás a MÚLTBAN történt és
    // véget ért, a történet mégis számít.
    fake_payments(fn (): PaymentRef => charged('failed'));

    $stoppedAt = $start->copy()->addDay();
    $resumedAt = $start->copy()->addDays(35);

    app()->instance(
        GatewayStopHistory::class,
        new class($stoppedAt, $resumedAt) implements GatewayStopHistory
        {
            public function __construct(private Carbon $stoppedAt, private Carbon $resumedAt) {}

            public function intervals(): array
            {
                return [new StopInterval($this->stoppedAt, $this->resumedAt)];
            }
        }
    );

    // Falióra szerint 36 nap telt el — ami a leállás nélkül RÉGEN túl volna
    // a 30 napos megszűnési küszöbön. A ténylegesen eltelt idő, a 34 napos
    // leállást levonva, mindössze 2 nap: a lépcső legfeljebb az ELSŐ fokig
    // lép (`past_due`, teljes hozzáféréssel — lásd „az ELŐFIZETÉS a lépcső
    // szerint lép" a nulladik napra), SOHA nem a 14. vagy 30. napi fokig.
    Carbon::setTestNow($start->copy()->addDays(36));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->not->toBeIn(['unpaid', 'canceled'])
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'like', '%written_off%')->count())->toBe(0);
});

it('a leállított idő kivonása után PONTOSAN readonly_after_days − 1 nap még past_due-n hagy (PR #101 review, SHOULD 5)', function () {
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $start = Carbon::parse('2026-05-04T11:00:00+02:00');
    Carbon::setTestNow($start);
    dunning_start($this->documentId, $this->customerId);

    fake_payments(fn (): PaymentRef => charged('failed'));

    // Hét napos leállás a folyamat ablakán belül — húsz fali nap mínusz hét
    // leállított nap PONTOSAN tizenhárom, eggyel a küszöb (14) alatt.
    $stoppedAt = $start->copy()->addDays(2);
    $resumedAt = $stoppedAt->copy()->addDays(7);

    app()->instance(
        GatewayStopHistory::class,
        new class($stoppedAt, $resumedAt) implements GatewayStopHistory
        {
            public function __construct(private Carbon $stoppedAt, private Carbon $resumedAt) {}

            public function intervals(): array
            {
                return [new StopInterval($this->stoppedAt, $this->resumedAt)];
            }
        }
    );

    // Nulladik nap: past_due, teljes hozzáféréssel.
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    // Húsz fali nap múlva — effektíve tizenhárom: MÉG past_due, nem unpaid.
    Carbon::setTestNow($start->copy()->addDays(20));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');
});

it('a leállított idő kivonása után PONTOSAN readonly_after_days napnál unpaid-re lép (PR #101 review, SHOULD 5)', function () {
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $start = Carbon::parse('2026-05-04T11:00:00+02:00');
    Carbon::setTestNow($start);
    dunning_start($this->documentId, $this->customerId);

    fake_payments(fn (): PaymentRef => charged('failed'));

    // Hat napos leállás — húsz fali nap mínusz hat leállított nap PONTOSAN
    // tizennégy, a küszöbön.
    $stoppedAt = $start->copy()->addDays(2);
    $resumedAt = $stoppedAt->copy()->addDays(6);

    app()->instance(
        GatewayStopHistory::class,
        new class($stoppedAt, $resumedAt) implements GatewayStopHistory
        {
            public function __construct(private Carbon $stoppedAt, private Carbon $resumedAt) {}

            public function intervals(): array
            {
                return [new StopInterval($this->stoppedAt, $this->resumedAt)];
            }
        }
    );

    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    Carbon::setTestNow($start->copy()->addDays(20));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('unpaid');
});

it('egy, a folyamat INDULÁSA ELŐTT lezárult leállás nem számít bele — a lépcső a megszokott ütemben lép (PR #101 review, SHOULD 5)', function () {
    config()->set('ventpay.dunning.readonly_after_days', 14);
    config()->set('ventpay.dunning.cancel_after_days', 30);

    $start = Carbon::parse('2026-05-04T11:00:00+02:00');

    // A leállás VÉGET ÉRT, mielőtt a folyamat egyáltalán elindult volna —
    // nincs átfedés a folyamat `[started_at, now]` ablakával, tehát nem
    // nyújthatja meg a napok számát.
    $stoppedAt = $start->copy()->subDays(10);
    $resumedAt = $start->copy()->subDays(5);

    app()->instance(
        GatewayStopHistory::class,
        new class($stoppedAt, $resumedAt) implements GatewayStopHistory
        {
            public function __construct(private Carbon $stoppedAt, private Carbon $resumedAt) {}

            public function intervals(): array
            {
                return [new StopInterval($this->stoppedAt, $this->resumedAt)];
            }
        }
    );

    Carbon::setTestNow($start);
    dunning_start($this->documentId, $this->customerId);

    fake_payments(fn (): PaymentRef => charged('failed'));

    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('past_due');

    // Pontosan a megszokott tizennegyedik napon — a korábban lezárult,
    // érintetlen leállás nélkül is pontosan ennyi kellene.
    Carbon::setTestNow($start->copy()->addDays(14));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->toBe('unpaid');
});

/**
 * HUMAN-QUEUE #80 review (PR #100) NIT: a TOCTOU, amit a `handle()` tetején
 * álló `isOffboarded()`-komment megnevez — a bérlő a menet INDULÁSA és egy
 * adott folyamat SORA közt lép ki. A `Payments::chargeOffSession()` ezt a
 * saját, friss olvasásával zárja; ami itt számít, az, hogy a létra ezt NEM
 * „a mi hibánk"-ként könyveli el: nincs `dunning_attempts` sor, a foglalás
 * elengedve, és a folyamat érintetlen — pont azért, mert a kártyát nem
 * kérdeztük meg, és a bérlő soha nem jön vissza, tehát egy `deferred` sor
 * itt örökre nőne, ugyanaz az append-only gond, amit a kivezetés teljes
 * kihagyása a menet elején már megold.
 */
it('ha a Payments choke point menet közben TenantOffboardedet dob (TOCTOU), nem rögzít sort, és a foglalást elengedi', function () {
    fake_payments(fn (): PaymentRef => throw new TenantOffboarded('mid-pass'));

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-05-05T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    $process = DB::table('dunning_processes')->first();

    expect(DB::table('dunning_attempts')->count())->toBe(0)
        ->and($process->state)->toBe('active')
        ->and((int) $process->attempts)->toBe(0)
        ->and($process->attempt_claimed_at)->toBeNull();
});

// HUMAN-QUEUE #80 (a): a kivezetett bérlő behajtás-kihagyása a maga dedikált,
// tranzakció nélküli tesztjében él —
// `tests/Feature/Dunning/OffboardedTenantDunningTest.php` —, mert a
// kivezetés jelzőjét csak az OWNER kapcsolat írhatja, és egy másik kapcsolat
// nem látja ennek a fájlnak a (visszagörgetett) tranzakciójában még el nem
// köteleződött bérlő-sort.

it('ÚTON LÉVŐ pénz (processing) mellett a létra MEGÁLL — nem mond le és nem ír le (#67)', function () {
    // Tulajdonosi döntés (2026-10-15, HUMAN-QUEUE #67): a `processing` fizetés
    // pénze már úton van — a vevő hozzáférését nem a mi meg nem hozott
    // döntésünk veheti el. `requires_action` mellett viszont a vevőnek kell
    // lépnie, ott a létra megy tovább (lent).
    fake_payments(fn (): PaymentRef => charged('failed'));
    app(Payments::class)->shouldReceive('documentsWithMoneyInFlight')->andReturn([$this->documentId]);

    dunning_start($this->documentId, $this->customerId);
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('subscriptions')->where('id', $this->subscriptionId)->value('state'))->not->toBe('canceled')
        ->and(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->count())->toBe(0);
});

it('ha a pénz már nincs úton, a létra UGYANAZON a folyamaton onnan folytatja, ahol a naptár tart (#67)', function () {
    fake_payments(fn (): PaymentRef => charged('failed'));
    $inFlight = [$this->documentId];
    app(Payments::class)->shouldReceive('documentsWithMoneyInFlight')->andReturnUsing(function () use (&$inFlight): array {
        return $inFlight;
    });

    dunning_start($this->documentId, $this->customerId);

    Carbon::setTestNow(Carbon::parse('2026-06-03T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open');

    // A fizetés elbukott: a következő passz a naptár szerint lép.
    $inFlight = [];
    Carbon::setTestNow(Carbon::parse('2026-06-03T12:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('uncollectible');
});

it('az úton lévő pénz sem tart örökké — a lemondási nap után legfeljebb in_flight_grace_days napig (#67)', function () {
    config()->set('ventpay.dunning.in_flight_grace_days', 14);
    fake_payments(fn (): PaymentRef => charged('failed'));
    app(Payments::class)->shouldReceive('documentsWithMoneyInFlight')->andReturn([$this->documentId]);

    dunning_start($this->documentId, $this->customerId);

    // A 30 + 14. napon már lép, akárhány lassú fizetés váltja is egymást.
    Carbon::setTestNow(Carbon::parse('2026-06-17T11:00:00+02:00'));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('uncollectible');
});

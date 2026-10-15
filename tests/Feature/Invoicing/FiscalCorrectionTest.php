<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Application\CorrectFiscalDocument;
use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A fiskális helyesbítő — HUMAN-QUEUE #62, tulajdonosi döntés 2026-09-20.
 *
 * AMI EDDIG HIÁNYZOTT, és amiért ez a kapu megnyílt: a `credit()` a
 * `billing_document.credited` leképzésén át visszaviszi az ADÓALAPOT és a
 * FIZETENDŐ ADÓT is — miközben semmilyen bizonylat nem keletkezett hozzá.
 * Élesben ez egy ÁFA-bevallási tétel okirat nélkül. A Számlázz.hu adapter
 * `correct()`-je addig `LogicException`-t dobott, tehát a helyesbítő útja nem
 * hogy nem működött: nem is létezett.
 *
 * A tulajdonos döntése az volt, hogy MEGÍRJUK — akkor is, ha az élő szolgáltató
 * ellen még nincs ellenőrizve. Ettől a #51 és a #3 **ellenőrzési** kapuvá vált
 * (stimmelnek-e az elemnevek), nem meg nem írt munkává; és az `INVOICING_LIVE`
 * továbbra is hamis, amíg valaki végig nem nézi.
 *
 * A HELYESBÍTŐ A HELYESBÍTŐHÖZ TARTOZIK, nem a bizonylathoz. Egy bizonylatot
 * többször lehet helyesbíteni, és mindegyik saját, megszámozott, NAV felé
 * bejelentett okirat — a `fiscal_documents` egyediségét ezért kellett
 * kettévágni.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->documents = app(BillingDocuments::class);
    $this->huf = app(Currencies::class)->get('HUF');
});

/**
 * Egy invoicer, ami azt teszi, amit mondunk neki — és megjegyzi, mit kapott.
 */
function correcting_invoicer(?callable $behaviour = null): ScriptedInvoicer
{
    $double = new ScriptedInvoicer(
        onIssue: $behaviour ?? fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
            kind: $request instanceof CorrectionRequest ? FiscalDocumentKind::Correction : FiscalDocumentKind::Invoice,
            externalId: 'EXT-'.Str::random(6),
            number: '2026-A-'.random_int(100, 999),
            isFiscal: true,
            navStatus: 'not_reported',
        ),
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    );

    app()->instance(Invoicer::class, $double);
    app()->forgetInstance(FiscalIssuance::class);

    return $double;
}

/**
 * Egy véglegesített bizonylat, KIÁLLÍTOTT számlával — mert helyesbíteni csak
 * azt lehet, amit a szolgáltató már megszámozott.
 */
function invoiced_document(): string
{
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);

    app(FiscalIssuance::class)->issueFor($documentId);

    return $documentId;
}

function credit_of(string $documentId, int $amount, string $key = 'k-1'): string
{
    test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részleges visszatérítés', $key);

    return (string) DB::table('billing_document_credits')
        ->where('billing_document_id', $documentId)
        ->where('idempotency_key', $key)
        ->value('id');
}

it('a HELYESBÍTŐ a javítandó számla SZÁMÁT viszi, és a visszaadandó összeget', function () {
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $number = (string) DB::table('fiscal_documents')->where('kind', 'invoice')->value('number');

    $creditId = credit_of($documentId, 5_000);

    app(FiscalIssuance::class)->correctFor($creditId);

    expect($invoicer->correctCalls)->toBe(1);

    $sent = $invoicer->lastCorrection;

    expect($sent)->not->toBeNull()
        // A SZOLGÁLTATÓ száma, nem a mienk. A hatodik tiltás szerint fiskális
        // sorszámot nem gyártunk — ez az egyetlen hely, ahol ilyen szám
        // egyáltalán létezik.
        ->and($sent->number)->toBe($number)
        // POZITÍV, visszaadandó összeg. Az adapter negálja, egyszer, ott, ahol
        // a szolgáltató szótára él.
        ->and($sent->amounts->gross->amountMinor)->toBe(5_000)
        // A NETTÓ és az ÁFA külön, mert a szolgáltató egyiket sem számolja
        // ki — ez az, ami a #62 (c)-t eldönti: az arányosított adó, amit
        // semmilyen kulcs nem adna vissza, egyszerűen az, amit elküldünk.
        ->and($sent->amounts->vat->amountMinor)->toBe(1_063)
        ->and($sent->amounts->net->amountMinor)->toBe(3_937)
        ->and($sent->buyer->postalCode)->toBe('1114')
        ->and($sent->reason)->toBe('Részleges visszatérítés')
        ->and($sent->buyer->name)->toBe('Teszt Ügyfél');
});

it('a HELYESBÍTŐ az eredeti TELJESÍTÉS napjára szól, nem a maira', function () {
    // Egy helyesbítő ahhoz az időszakhoz tartozik, amihez a teljesítés — a
    // mai napra dátumozva olyan hónapba kerülne, aminek semmi köze hozzá.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);

    app(FiscalIssuance::class)->correctFor($creditId);

    // Az eredeti bizonylat teljesítési napja: a kiszolgált periódus utolsó
    // napja a bérlő naptárában (félig nyitott periódus, ezért a vég előtti) —
    // vagy, ha korábbi, a bizonylat kiállításáé (előre számlázás, #119 d). A
    // fixture előre számlázott alakú, tehát itt a kiállítás napja.
    $zone = (string) DB::table('tenants')->where('id', app(TenantContext::class)->id())->value('timezone');
    $document = $this->documents->find($documentId);
    $expected = min(
        $document->periodEnd->copy()->subSecond()->setTimezone($zone)->format('Y-m-d'),
        $document->raisedAt->copy()->setTimezone($zone)->format('Y-m-d'),
    );

    expect($invoicer->lastCorrection->fulfilmentDate)->toBe($expected);
});

it('KÉT helyesbítő KÉT fiskális bizonylatot ad', function () {
    // A migráció oka. A régi egyediség `(bérlő, bizonylat, fajta)` volt, ami
    // bizonylatonként EGY helyesbítőt engedett — a második ütközött volna, és
    // az ütközés egy MÁR ELKÜLDÖTT szolgáltatói hívás után érkezett volna meg.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();

    $first = credit_of($documentId, 5_000, 'k-1');
    $second = credit_of($documentId, 2_000, 'k-2');

    app(FiscalIssuance::class)->correctFor($first);
    app(FiscalIssuance::class)->correctFor($second);

    expect($invoicer->correctCalls)->toBe(2)
        ->and(DB::table('fiscal_documents')->where('kind', 'correction')->count())->toBe(2);
});

it('UGYANAZT a helyesbítőt kétszer kérve a szolgáltatót EGYSZER hívjuk', function () {
    // Ugyanaz az ígéret, mint a kiállításnál: egy ismételt job nem kér második
    // valódi, megszámozott bizonylatot.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);

    $first = app(FiscalIssuance::class)->correctFor($creditId);
    $second = app(FiscalIssuance::class)->correctFor($creditId);

    expect($second)->toBe($first)
        ->and($invoicer->correctCalls)->toBe(1);
});

it('a helyesbítő IDEMPOTENCIA-KULCSA a helyesbítőből származik, nem a bizonylatból', function () {
    // Bizonylatból származtatva a második helyesbítő ugyanazt a kulcsot vinné,
    // és a szolgáltató a kettőt egynek olvasná.
    correcting_invoicer();
    $documentId = invoiced_document();

    $first = credit_of($documentId, 5_000, 'k-1');
    $second = credit_of($documentId, 2_000, 'k-2');

    app(FiscalIssuance::class)->correctFor($first);
    app(FiscalIssuance::class)->correctFor($second);

    $keys = DB::table('fiscal_documents')->where('kind', 'correction')->pluck('idempotency_key')->all();

    expect($keys)->toContain('fiscal:correction:'.$first)
        ->and($keys)->toContain('fiscal:correction:'.$second);
});

it('KIÁLLÍTOTT SZÁMLA NÉLKÜL nincs mit helyesbíteni — és ezt kimondja', function () {
    // Nem találunk ki számot: a hatodik tiltás szerint fiskális sorszámot nem
    // gyártunk, tehát ha a szolgáltató még nem adott egyet, nincs őszinte
    // okirat, amit el lehetne küldeni.
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);

    $creditId = credit_of($documentId, 5_000);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))
        ->toThrow(RuntimeException::class, 'nothing for a correction to correct');
});

it('a HELYESBÍTŐ nélküli fajták továbbra is bizonylatonként EGYEK', function () {
    // A migráció a `correction`-t emelte ki, a többit nem: két számla egy
    // teljesítésre továbbra is két számla egy eladásra.
    correcting_invoicer();
    $documentId = invoiced_document();

    $row = DB::table('fiscal_documents')->where('kind', 'invoice')->first();

    expect(fn () => DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => (string) $row->invoicer_account_id,
        'kind' => 'invoice',
        'state' => 'pending',
        'idempotency_key' => 'masodik-szamla',
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('egy KORREKCIÓ csak helyesbítőre hivatkozhat, és egy SZÁMLA egyikre sem', function () {
    // A kényszer három tényt tart együtt: egy korrekciónak MEG KELL mondania,
    // mit korrigál; egy sztornó MONDHATJA (mert az is származhat teljes
    // helyesbítőből); és minden más fajta — számla, díjbekérő, nyugta — NEM,
    // mert azokat nem helyesbítő szüli.
    correcting_invoicer();
    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);
    $row = DB::table('fiscal_documents')->where('kind', 'invoice')->first();

    $insert = fn (string $kind, ?string $credit): bool => DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'billing_document_credit_id' => $credit,
        'invoicer_account_id' => (string) $row->invoicer_account_id,
        'kind' => $kind,
        'state' => 'pending',
        'idempotency_key' => 'k-'.Str::random(8),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::transaction(fn () => $insert('correction', null)))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => $insert('proforma', $creditId)))->toThrow(QueryException::class);

    // A sztornó viszont mehet helyesbítővel: egy TELJES helyesbítő sztornót
    // szül (spec 13.3), és annak meg kell mondania, melyikből származik.
    expect($insert('storno', $creditId))->toBeTrue();
});

it('a HELYESBÍTŐ ESEMÉNYE FÜGGETLEN munkát indít, nem a hívó szálán dolgozik', function () {
    // A `.claude/rules/invoicing.md`: a fiskális kiállítás soha nem blokkolja
    // a fizetést, és fordítva. A helyesbítő ugyanígy: a `credit()` a könyvelést
    // mozdítja, a szolgáltatói hívás a soron következő munkásé — egy harmadik
    // fél időtúllépése nem lehet benne abban a műveletben, ami a helyesbítőt
    // kiállította.
    //
    // Az esemény innen megy, nem a `credit()`-ből: a relay az, ami publikál, és
    // a hallgató azt hallja. A teszt ezért magát az eseményt küldi, ahogy az
    // `IssueFiscalDocumentJobTest` is.
    Queue::fake();
    fiscal_correction_book_finalisation('doc-1');

    Event::dispatch(new OutboxEvent(
        'billing_document.credited',
        // Teljes payload: a relay MINDEN hallgatónak publikál, és a ledger
        // leképzése joggal utasítja el a hiányos eseményt. A teszt tárgya a
        // számlázási hallgató, nem az, hogy egy csonka esemény mit csinál.
        [
            'credit_id' => 'credit-1',
            'billing_document_id' => 'doc-1',
            'total_minor' => 5_000,
            'tax_minor' => 1_063,
            'receivable_relief_minor' => 5_000,
            'refund_due_minor' => 0,
            'currency' => 'HUF',
        ],
        (string) Str::uuid(),
        $this->tenant->id,
    ));

    Queue::assertPushed(
        CorrectFiscalDocument::class,
        fn (CorrectFiscalDocument $job): bool => $job->creditId === 'credit-1'
            && $job->tenantId === $this->tenant->id
    );
});

it('a HELYESBÍTŐ azonosítója NÉLKÜL a hallgató nem talál ki egyet', function () {
    // Egy esemény, ami nem mond helyesbítő-azonosítót, nem cselekvésre való —
    // és egy kitalált azonosítóval indított munka egy nem létező okiratot
    // kérne a szolgáltatótól.
    Queue::fake();
    fiscal_correction_book_finalisation('doc-1');

    Event::dispatch(new OutboxEvent(
        'billing_document.credited',
        [
            'billing_document_id' => 'doc-1',
            'total_minor' => 5_000,
            'tax_minor' => 1_063,
            'receivable_relief_minor' => 5_000,
            'refund_due_minor' => 0,
            'currency' => 'HUF',
        ],
        (string) Str::uuid(),
        $this->tenant->id,
    ));

    Queue::assertNotPushed(CorrectFiscalDocument::class);
});

it('a TELJES helyesbítő SZTORNÓT szül, nem helyesbítőt', function () {
    // A második reviewer blokkolója, és a repó SAJÁT kimondott szabálya:
    // spec 13.3 és `.claude/rules/invoicing.md` egyaránt azt mondja, hogy
    // teljes visszatérítés → sztornó, részleges → helyesbítő, és hogy „a
    // döntés EGY HELYEN él, tesztelve". A `StornoOrCorrection` ott is volt,
    // tesztelve — **nulla éles hívóval**, miközben a `storno()` metódus és a
    // `storno` képesség mellette holt kód volt.
    //
    // A két okirat JOGILAG MÁST ÁLLÍT: a helyesbítő azt mondja, „másképp
    // történt", a sztornó azt, hogy „nem történt meg". Egy teljes
    // visszatérítésre kiadott helyesbítő megszámozott, NAV felé bejelentett,
    // rossz állítást tevő bizonylat, aminek a visszaútja egy újabb sztornó.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $number = (string) DB::table('fiscal_documents')->where('kind', 'invoice')->value('number');

    $creditId = credit_of($documentId, 12_700);

    app(FiscalIssuance::class)->correctFor($creditId);

    expect($invoicer->stornoCalls)->toBe(1)
        ->and($invoicer->correctCalls)->toBe(0)
        ->and($invoicer->lastStorno->number)->toBe($number)
        ->and(DB::table('fiscal_documents')->where('kind', 'storno')->count())->toBe(1);
});

it('KÉT RÉSZLEGES helyesbítő a teljes összegre KÉT helyesbítő, nem sztornó', function () {
    // A döntés helyesbítőnként dől el, nem a futó összegre. Két részlet, ami
    // véletlenül kiadja a végösszeget, nem mondja azt, hogy az eladás nem
    // történt meg — egyikük sem.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();

    $first = credit_of($documentId, 7_000, 'k-1');
    $second = credit_of($documentId, 5_700, 'k-2');

    app(FiscalIssuance::class)->correctFor($first);
    app(FiscalIssuance::class)->correctFor($second);

    expect($invoicer->correctCalls)->toBe(2)
        ->and($invoicer->stornoCalls)->toBe(0);
});

it('a KIMARADÁS utáni újrapróbálás VISSZAKÉRDEZ, a helyesbítő saját nevén', function () {
    // A számlára három teszt őrzi ezt; a helyesbítőre egy sem volt. A
    // hivatkozás a `credit:<uuid>` — a bizonylaté nem elég, mert két
    // helyesbítő ugyanazt a `rendelesSzam`-ot vinné, és a visszakérdezés
    // azzal válaszolna, amelyik előbb volt: „már kiállítva", a ROSSZ
    // bizonylatról.
    //
    // Prefix nélkül keresve a visszakérdezés SOHA nem találna semmit — és egy
    // időtúllépés után minden újrapróbálás MÁSODIK valódi helyesbítőt kérne.
    // A SZÁMLA kiállítása sikerül, a helyesbítő nem: a script a kérés
    // alakjából dönt, mert ugyanaz a dubló szolgálja ki mindkettőt.
    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof CorrectionRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1',
            number: '2026-A-1',
            isFiscal: true,
            navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);

    // Az első kérdezés elhasal — a `correctFor()` elnyeli és a sorban hagyja.
    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    expect($invoicer->lookups)->toBe(0, 'Az ELSŐ kérés előtt nincs mit visszakérdezni.');

    // A MÁSODIK kísérlet előbb VISSZAKÉRDEZ. A dubló továbbra sem válaszol,
    // tehát ez is elhasal — de a visszakérdezés megtörtént, és ez a mérendő.
    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    expect($invoicer->lookups)->toBe(1)
        ->and($invoicer->lookedUpFor)->toBe(['credit:'.$creditId]);
});

it('a NULL DRIVER számára kiállított bizonylatot nem helyesbítjük élesben', function () {
    // A `NULL-INV-…` szám `issued`, de nem FISKÁLIS — és az `is_fiscal` oszlop
    // pontosan ezért létezik: a saját migrációja mondja, hogy nélküle „minden
    // későbbi olvasó `issued`-ot lát és elhiszi". A `correctionRequest()` most
    // ilyen olvasó lett.
    //
    // Élő szolgáltatónak elküldve a `NULL-INV-…` javítandó számként
    // elutasítást hoz — és az elutasítást SOHA nem próbáljuk újra: maradna egy
    // ledger-tétel, ami visszavette az ÁFÁ-t, okirat nélkül, tartósan.
    correcting_invoicer(fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'NULL-EXT-1',
        number: 'NULL-INV-0001',
        // Nem fiskális: a null driver sosem az.
        isFiscal: false,
        navStatus: 'not_reported',
    ));

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $creditId = credit_of($documentId, 5_000);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))
        ->toThrow(RuntimeException::class, 'no issued fiscal invoice');
});

it('a BIZONYTALAN KIMENETELŰ sztornót NEM küldjük el másodszor', function () {
    // A harmadik kör blokkolója. A sztornó-ág örökölte a helyesbítő
    // visszakérdezését — csak épp a sztornó törzse SEMMILYEN saját
    // hivatkozást nem vitt ki, tehát a visszakérdezés olyasmire keresett,
    // amit a szolgáltató soha nem látott: nem talált semmit, és a
    // `?? askFor()` MÁSODSZOR sztornózott egy már érvénytelenített számlát.
    //
    // A törzs mostantól viszi a hivatkozást és a kulcsot — de hogy az
    // `xmlszamlast` elfogadja-e, az a #3 kérdése. Amíg nincs válasz, a
    // bizonytalan kimenetel NEM újrapróbálás: „nem tudom megmondani" és „nem
    // történt semmi" két különböző válasz, és a sztornónál a másodiknak
    // hinni egy visszafordíthatatlan okirat.
    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1',
            number: '2026-A-1',
            isFiscal: true,
            navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);
    expect($invoicer->stornoCalls)->toBe(1);

    // A második kísérlet visszakérdez, nem talál — és MEGÁLL.
    app(FiscalIssuance::class)->correctFor($creditId);

    expect($invoicer->stornoCalls)->toBe(1, 'A sztornó másodszor is elment.')
        // A KÜLSŐ AZONOSÍTÓRA — az az egyetlen hivatkozás, amit az
        // `xmlszamlast` törzse kivisz. A `rendelesSzam`-ra keresve a
        // szolgáltató mindig „nincs ilyen"-t mondana, és az itt mért
        // megállás akkor sem a valóságot tükrözné, ha a sztornó megvan.
        ->and($invoicer->lookedUpByKey)->toBe(['credit:'.$creditId])
        ->and($invoicer->lookedUpFor)->toBe([]);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    // `failed`, nem `pending`: az elutasítás azt jelenti, hogy EMBER kell ide,
    // és a kód megmondja, melyik ember melyik számlát nézze meg.
    expect($row->state)->toBe('failed')
        ->and($row->last_error_code)->toBe('storno_outcome_unknown');
});

it('az ELSŐ kísérlet EGYIK ágon sem kérdez vissza — nincs mit keresni', function () {
    // A cím korábban azt ígérte, hogy a két ág MÁS néven keres; csak épp
    // egyik ág sem újrapróbálás, tehát mindkét számláló üres, és a teszt a
    // saját címét nem mérte. A mérés a szomszédos két tesztben van; ez itt a
    // párjuk: az első kérés előtt nincs mit visszakérdezni, se a
    // helyesbítőnek, se a sztornónak.
    $invoicer = correcting_invoicer(fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'EXT-1',
        number: '2026-A-1',
        isFiscal: true,
        navStatus: 'not_reported',
    ));

    $documentId = invoiced_document();

    // Részleges: helyesbítő. A visszakérdezés a RENDELÉSSZÁMRA megy.
    $partial = credit_of($documentId, 5_000, 'k-partial');
    app(FiscalIssuance::class)->correctFor($partial);

    // Teljes a maradékra: sztornó. A visszakérdezés a KÜLSŐ AZONOSÍTÓRA.
    $full = credit_of($documentId, 7_700, 'k-full');
    app(FiscalIssuance::class)->correctFor($full);

    expect($invoicer->lookedUpFor)->toBe([])
        ->and($invoicer->lookedUpByKey)->toBe([]);
});

it('a KIMARADT sztornót a visszakérdezés MEGTALÁLJA — és nem kell hozzá ember', function () {
    // A `storno_outcome_unknown` mostantól azt jelenti, amit mond: tényleg nem
    // tudjuk. Eddig azt is ezzel a kóddal zártuk le, ami VAN — mert a keresés
    // olyan mezőre ment, amit a sztornó törzse nem tölt ki. Egy ember dolga
    // volt megállapítani azt, amit a szolgáltatótól egy kérdéssel meg lehet
    // tudni.
    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1',
            number: '2026-A-1',
            isFiscal: true,
            navStatus: 'not_reported',
        );
    });

    // A szolgáltatónál MEGVAN: a sztornó első kérése megérkezett, csak a
    // válasz veszett el.
    $invoicer->onLookupByKey = fn (string $key): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Storno,
        externalId: 'EXT-ST-1',
        number: '2026-A-2',
        isFiscal: true,
        navStatus: 'not_reported',
        // És KIMONDJA, hogy érvénytelenítés. A visszakérdezés a legfrissebb
        // dokumentumot adja, ami az azonosítót hordozza, és ez a mező az
        // egyetlen, ami megkülönbözteti a sztornót magától a számlától.
        providerType: 'SS',
    );

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);
    expect($invoicer->stornoCalls)->toBe(1);

    app(FiscalIssuance::class)->correctFor($creditId);

    expect($invoicer->stornoCalls)->toBe(1, 'A sztornó másodszor is elment.')
        // A KÜLSŐ AZONOSÍTÓRA kérdezett vissza, nem a rendelésszámra.
        ->and($invoicer->lookedUpByKey)->toBe(['credit:'.$creditId])
        ->and($invoicer->lookedUpFor)->toBe([]);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-2');
});

it('a MEGÉPÍTHETETLEN kérés a HÍVÁS közben is kísérletsort ír, nem néma pendinget', function () {
    // A nyelv-ellenőrzés az adapterben van — ott, ahol a szolgáltató szótára —,
    // tehát a kérés ÉPÍTÉSE közben derül ki, ami a claim UTÁN történik. Az
    // első alakom `InvalidArgumentException`-t dobott, ami a catch-all ágra
    // esett: az elengedi a bérletet és újradob, tehát a sor `pending` maradt
    // kísérletsor nélkül, hibakód nélkül és PLAFON nélkül — az `attempts` a
    // maximum fölé mászott volna, az egyetlen nyom egy `failed_jobs` sor.
    //
    // Egy elgépelt konfigurációnak ugyanolyan olvashatónak kell lennie, mint
    // egy elutasításnak.
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'kulcs');
    // The test world issues on the Számlázz.hu test account (A3).
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'kulcs');
    DB::table('invoicer_accounts')->update(['provider' => 'szamlazz']);
    // `cs`, nem `cz`: a cseh ISO-kódja, amit a saját lokalizációnk használ.
    config()->set('ventpay.invoicing.szamlazz.language', 'cs');

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class);

    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('pending')
        ->and($row->last_error_code)->toBe('request_not_buildable')
        ->and($row->claimed_at)->toBeNull()
        ->and((int) $row->attempts)->toBe(1);

    // És a kísérlet nyomot hagyott, a hibaüzenettel — ez mondja meg az
    // operátornak, MIT kell átírnia.
    $attempt = DB::table('fiscal_document_attempts')
        ->where('fiscal_document_id', $row->id)
        ->first();

    expect($attempt)->not->toBeNull()
        // `unknown`, ugyanazzal a szóval, amit az építési ág használ erre az
        // eseményre — a nyolcéves nyom fölé írt lekérdezés nem hasadhat ketté
        // aszerint, hogy a hiba az építés közben vagy a hívás közben derült ki.
        ->and($attempt->outcome)->toBe('unknown')
        ->and($attempt->error_message)->toContain('cs');
});

it('és a PLAFONON hangosan adja fel — nem némán', function () {
    // A komment azt ígéri, hogy ez ugyanolyan hangosan áll meg, mint egy
    // elutasítás. A másik két kimerülési ág `Log::error`-t ír; enélkül ez az
    // ág nyolc kísérlet után CSENDBEN tenné `abandoned`-be a bizonylatot, és
    // az egyetlen nyom egy hibakód lenne egy soron, amit senki nem néz, amíg
    // nem keresi. Egy ígéret, amit a kód nem tart be, rosszabb, mint ha nem
    // állna ott.
    config()->set('ventpay.invoicing.max_attempts', 1);
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'kulcs');
    // The test world issues on the Számlázz.hu test account (A3).
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'kulcs');
    DB::table('invoicer_accounts')->update(['provider' => 'szamlazz']);
    config()->set('ventpay.invoicing.szamlazz.language', 'cs');

    Log::spy();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('abandoned');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'could never be built')
            && $context['billing_document_id'] === $documentId)
        ->once();
});

it('az EMBERI MEGÁLLAPÍTÁS megmarad, ha a szolgáltatót meg sem kérdeztük', function () {
    // A `claim()` szándékosan elkölti az `outcome_established_at`-et: egyetlen
    // küldésre szól, mert amint kérdeztünk, az állapot megint ismeretlen. De
    // ha SEMMIT nem kérdeztünk — bármi dob a foglalás és a szolgáltató között
    // —, akkor amit az ember megállapított, az még mindig igaz. Elköltve újra
    // el kellene mennie megnézni ugyanazt, a mi hibánk miatt.
    $invoicer = correcting_invoicer();

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    // Egy sztornó-sor, megállapított kimenetellel — ahogy a visszanyitás
    // parancsa hagyja.
    app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    DB::table('fiscal_documents')->where('id', $row->id)->update([
        'state' => 'pending',
        'outcome_established_at' => now(),
        'claimed_at' => null,
    ]);

    // És most bármi dobjon, ami nem kimaradás és nem elutasítás.
    correcting_invoicer(function (object $request): FiscalDocumentResult {
        throw new RuntimeException('váratlan');
    });

    unset($invoicer);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RuntimeException::class);

    expect(DB::table('fiscal_documents')->where('id', $row->id)->value('outcome_established_at'))
        ->not->toBeNull('Az ember megállapítása elveszett egy olyan kísérleten, ami el sem ment.');
});

it('a visszakérdezés NEM fogadja el a SZÁMLÁT a sztornó helyett', function () {
    // A legrosszabb elérhető kimenetel: a lekérdezés a legfrissebb
    // dokumentumot adja vissza, ami az azonosítót hordozza, és ugyanaz az
    // azonosító a számlán és az érvénytelenítésén is ott lehet. Ha a számla
    // maga válaszol arra, hogy „megtörtént-e a sztornó", akkor a szolgáltatónál
    // a számla ÉLVE marad, miközben a ledger és a jóváírás azt mondja, hogy
    // érvénytelenítettük — és soha semmi nem mond ellent hangosan.
    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1',
            number: '2026-A-1',
            isFiscal: true,
            navStatus: 'not_reported',
        );
    });

    // A szolgáltató válaszol — csak épp a SZÁMLÁVAL.
    $invoicer->onLookupByKey = fn (string $key): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'EXT-1',
        number: '2026-A-1',
        isFiscal: true,
        navStatus: 'not_reported',
        providerType: 'SZ',
    );

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    // Nem „kiállítva 2026-A-1 néven": megáll, és embert kér.
    expect($row->state)->toBe('failed')
        ->and($row->last_error_code)->toBe('storno_outcome_unknown')
        ->and($row->number)->toBeNull()
        ->and($invoicer->stornoCalls)->toBe(1);
});

it('a MEG NEM NEVEZETT fajta sem elég — a hallgatás nem megerősítés', function () {
    // Ha a válasz nem mondja meg, mi ez a dokumentum, akkor nem tudjuk, hogy
    // az érvénytelenítés megtörtént-e. A szigorú olvasat ára az, hogy ilyenkor
    // egy ember megy el megnézni — pontosan úgy, ahogy a visszakérdezés előtt
    // is tette. Ez a jó irányba tévedés.
    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1',
            number: '2026-A-1',
            isFiscal: true,
            navStatus: 'not_reported',
        );
    });

    $invoicer->onLookupByKey = fn (string $key): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Storno,
        externalId: 'EXT-ST-1',
        number: '2026-A-2',
        isFiscal: true,
        navStatus: 'not_reported',
        // Nincs `providerType`.
    );

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    app(FiscalIssuance::class)->correctFor($creditId);

    expect(DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('state'))
        ->toBe('failed');
});

it('a MÁR SZTORNÓZOTT bizonylat teljes helyesbítése BESZÉDESEN áll meg', function () {
    // A kényszer is elkapná — de nyers `QueryException`-ként, aminek a jobbra
    // csak az OSZTÁLYNEVE jut el: nyolc újrapróbálás és egy dead letter, és az
    // operátor sehonnan nem tudja meg, hogy a számlának MÁR van sztornója.
    correcting_invoicer();
    $documentId = invoiced_document();
    $row = DB::table('fiscal_documents')->where('kind', 'invoice')->first();

    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => (string) $row->invoicer_account_id,
        'kind' => 'storno',
        'state' => 'issued',
        'external_id' => 'EXT-ST',
        'number' => '2026-S-1',
        'is_fiscal' => true,
        'issued_at' => now(),
        'idempotency_key' => 'kezi-sztorno',
        'attempts' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))
        ->toThrow(RuntimeException::class, 'already been stornoed');
});

it('a MEG NEM ÉPÍTHETŐ kérés KÍSÉRLETET éget el, nem zárja le a bizonylatot', function () {
    // A null driveren MINDEN számla nem-fiskális, tehát minden helyesbítő
    // ezen az ágon fut — ez nem határeset, hanem a fejlesztői/staging NORMÁL
    // útja. Nyitva hagyott sorral minden helyesbítő egy `pending`,
    // `attempts=0` szemetet hagyna, amit semmi nem visz `abandoned`-be.
    //
    // DE LEZÁRNI SEM SZABAD. Az első javításom `failed`-re állította, ami
    // VÉGLEGES — és a „nincs kiállított fiskális számla" előfeltétel nem
    // állandó: egy egyetlen időtúllépést elkapott számla `pending`, hatvan
    // másodperces visszalépéssel. Az abban az ablakban érkező helyesbítő
    // örökre lezáródott volna, egy perccel az előtt, hogy a számla kiáll.
    //
    // Ezért a kimaradás-ág alakját veszi fel: a kísérlet elég, a hiba
    // rögzítve, a sor újrapróbálható a rendes plafonig.
    correcting_invoicer(fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'NULL-EXT-1',
        number: 'NULL-INV-0001',
        isFiscal: false,
        navStatus: 'not_reported',
    ));

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $creditId = credit_of($documentId, 5_000);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RuntimeException::class);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    expect($row->state)->toBe('pending', 'A bizonylat véglegesen lezáródott egy átmeneti előfeltétel miatt.')
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->last_error_code)->toBe('request_not_buildable')
        // És a kísérlet NYOMOT hagy: a `fiscal_document_attempts` az, amivel
        // egy adóvita megválaszolható, és egy `failed` bizonylat nulla
        // kísérlettel nem válaszol meg semmit.
        ->and(DB::table('fiscal_document_attempts')->where('fiscal_document_id', $row->id)->count())->toBe(1);
});

it('a MEG NEM ÉPÍTHETŐ kérés a PLAFONON adja fel, hangosan', function () {
    // A szemét elkerülésének másik fele: nyolc kísérlet után `abandoned`, nem
    // örök `pending`. Egy hetes pending sor pontosan úgy néz ki, mint egy
    // perces.
    config()->set('ventpay.invoicing.max_attempts', 2);

    correcting_invoicer(fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'NULL-EXT-1',
        number: 'NULL-INV-0001',
        isFiscal: false,
        navStatus: 'not_reported',
    ));

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $creditId = credit_of($documentId, 5_000);

    foreach (range(1, 2) as $ignored) {
        expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RuntimeException::class);
    }

    expect(DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('state'))
        ->toBe('abandoned');
});

it('a SZÁMLA ELŐTT érkező helyesbítő MEGVÁRJA a számlát', function () {
    // A B4 forgatókönyve, végigjátszva. A két job ugyanazon a soron fut, négy
    // munkással — a sorrendjük nincs garantálva, és egy relay-utolérés a
    // `finalized`-et és a `credited`-et egy ürítésben publikálja.
    $issued = false;

    correcting_invoicer(function (object $request) use (&$issued): FiscalDocumentResult {
        if ($request instanceof CorrectionRequest) {
            return new FiscalDocumentResult(
                kind: FiscalDocumentKind::Correction,
                externalId: 'EXT-C', number: '2026-A-2', isFiscal: true, navStatus: 'not_reported',
            );
        }

        if (! $issued) {
            // Az ELSŐ kiállítási kísérlet időtúllépést kap.
            $issued = true;

            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-I', number: '2026-A-1', isFiscal: true, navStatus: 'not_reported',
        );
    });

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);

    // A számla elakad — `pending`, visszalépéssel.
    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))->toThrow(InvoicerUnavailable::class);

    // A helyesbítő ebben az ablakban érkezik, és nem talál kiállított számlát.
    $creditId = credit_of($documentId, 5_000);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RuntimeException::class);

    // A számla a következő körben kiáll…
    app(FiscalIssuance::class)->issueFor($documentId);

    // …és a helyesbítő MOST már meg tud születni. Ez az az állítás, ami az
    // előző alakomban hamis volt: ott a sor `failed` volt, örökre.
    app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-2');
});

it('a MEGÁLLT bizonylat VISSZANYITHATÓ — és csak ember nyithatja', function () {
    // A kör két új utat csinált a `failed`-be, és nullát kifelé. A
    // `retryOrRefuse()` saját üzenete azt ígéri, hogy „ember veszi kézbe" —
    // eddig nem volt mivel.
    //
    // Nem újrapróbálás: az operátor megnézte a szolgáltatónál, hogy mi van
    // ott, és az indok ezt rögzíti. A kísérletszámláló NEM nullázódik — hogy
    // hányszor kérdeztük meg a szolgáltatót, az tény a bizonylatról.
    //
    // A sor mozdulását mérjük, nem azt, mit csinál utána a job — azt a
    // „MUNKÁT is indít" teszt méri. `Queue::fake()` nélkül a sync driver
    // azonnal lefuttatná, a dubló megint elutasítana, és a sor visszaesne
    // `failed`-be: a teszt a rossz dolgon bukna.
    Queue::fake();

    $invoicer = correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1', number: '2026-A-1', isFiscal: true, navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);
    app(FiscalIssuance::class)->correctFor($creditId);

    $fiscalId = (string) DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('id');

    expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('state'))->toBe('failed');

    $this->artisan('ventpay:reopen-fiscal-document', [
        'tenant' => $this->tenant->id,
        'document' => $fiscalId,
        '--reason' => 'A szolgáltatónál nincs sztornó erre a számlára, ellenőrizve 2026-04-11',
        '--operator' => 'Kovács Anna, pénzügy',
    ])->assertSuccessful();

    $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();

    expect($row->state)->toBe('pending')
        // A számláló MARAD: a kérdezés megtörtént.
        ->and((int) $row->attempts)->toBe(2);

    // És nyomot hagy, az indokkal és a KIMONDOTT névvel.
    $audit = DB::table('audit_logs')->where('action', 'fiscal_document.reopened')->first();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $audit->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['stated_operator'])->toBe('Kovács Anna, pénzügy')
        ->and($changes['was'])->toBe('failed')
        ->and($changes['last_error_code'])->toBe('storno_outcome_unknown');
});

it('a KIÁLLÍTOTT bizonylatot nem lehet visszanyitni', function () {
    // Ott valódi, megszámozott okirat van. Visszanyitva a szolgáltatót egy
    // MÁSODIKÉRT kérdeznénk meg — az a hiba, amit ennek az osztálynak minden
    // őre megelőzni hivatott.
    correcting_invoicer();
    $documentId = invoiced_document();
    $fiscalId = (string) DB::table('fiscal_documents')->where('kind', 'invoice')->value('id');

    expect(fn () => app(FiscalIssuance::class)->reopen($fiscalId, 'indok', 'Teszt Operátor'))
        ->toThrow(InvalidArgumentException::class, 'is issued');
});

it('INDOK vagy NÉV nélkül nincs visszanyitás', function () {
    correcting_invoicer();
    $documentId = invoiced_document();
    $fiscalId = (string) DB::table('fiscal_documents')->where('kind', 'invoice')->value('id');

    expect(fn () => app(FiscalIssuance::class)->reopen($fiscalId, '  ', 'Teszt'))
        ->toThrow(InvalidArgumentException::class, 'reason')
        ->and(fn () => app(FiscalIssuance::class)->reopen($fiscalId, 'indok', ' '))
        ->toThrow(InvalidArgumentException::class, 'the person deciding');
});

it('az ÚJRAPRÓBÁLÁS a SOR fajtáját követi, nem egy friss döntést', function () {
    // Az `openCorrection()` az újrapróbáláson NEM fut le — a sor már megvan.
    // Ha a kérés alakját mégis frissen számolnánk, egy régebbi, `correction`
    // fajtájú sorra SZTORNÓ menne ki, `fiscal:correction:…` kulccsal: a
    // szolgáltató egy sztornót kapna egy olyan kulcs alatt, ami helyesbítőt
    // mond, miközben az egyediségi index és a kulcs már elkötelezte magát.
    //
    // Ez a MÉRHETŐ ága annak, hogy a kérés alakja a sorból jön — és egy
    // fájlátrendezés közben egyszer már kiesett innen.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);
    $row = DB::table('fiscal_documents')->where('kind', 'invoice')->first();

    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'billing_document_credit_id' => $creditId,
        'invoicer_account_id' => (string) $row->invoicer_account_id,
        'kind' => 'correction',
        'state' => 'pending',
        'idempotency_key' => 'fiscal:correction:'.$creditId,
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(FiscalIssuance::class)->correctFor($creditId);

    expect($invoicer->correctCalls)->toBe(1, 'A sor helyesbítőt mond; sztornó ment ki.')
        ->and($invoicer->stornoCalls)->toBe(0);
});

it('a VISSZANYITÁS MUNKÁT is indít, nem csak állapotot ír', function () {
    // A parancs azt írja ki, hogy „a következő kiállítási futás megkérdezi a
    // szolgáltatót". Nincs ilyen futás: a két jobot egy-egy outbox-hallgató
    // indítja, és azok az események nem tüzelnek újra. A sor `pending` lett
    // volna, és senki nem veszi fel — az operátor elvégzi a munkát, sikert
    // lát, és semmi nem történik.
    //
    // Külön súlyos, mert az ELŐZŐ kör blokkolóját ennek a parancsnak a
    // LÉTEZÉSÉRE hivatkozva zártuk le.
    // A helyesbítő VALÓDIAN elakad: a szolgáltató elutasítja, és az
    // elutasítást soha nem próbáljuk újra. Kézzel `failed`-re írni nem
    // lehetne — a séma tiltja a számmal rendelkező bukott sort, és jogosan.
    correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof CorrectionRequest) {
            throw InvoicerRejected::withCode('szamlazz_3');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1', number: '2026-A-1', isFiscal: true, navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);
    $fiscalId = app(FiscalIssuance::class)->correctFor($creditId);

    expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('state'))->toBe('failed');

    Queue::fake();

    app(FiscalIssuance::class)->reopen($fiscalId, 'Ellenőrizve a szolgáltatónál', 'Teszt Operátor');

    Queue::assertPushed(
        CorrectFiscalDocument::class,
        fn (CorrectFiscalDocument $job): bool => $job->creditId === $creditId
    );
});

it('a SZÁMLA visszanyitása a KIÁLLÍTÓ jobot indítja', function () {
    Queue::fake();
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    $fiscalId = app(FiscalIssuance::class)->issueFor($documentId);

    DB::table('fiscal_documents')->where('id', $fiscalId)->update(['state' => 'abandoned']);

    app(FiscalIssuance::class)->reopen($fiscalId, 'Indok', 'Teszt Operátor');

    Queue::assertPushed(
        IssueFiscalDocument::class,
        fn (IssueFiscalDocument $job): bool => $job->billingDocumentId === $documentId
    );
});

it('a visszanyitó folyamat óraeltolódás alatt sem bukik a CHECK kényszeren (PR #91 review NIT)', function () {
    // `created_at` a valódi (nem mockolt) DB pillanatból ered — a sor
    // keletkezésekor. Ha a visszanyitó `reopen()` PHP-oldali óráját ide,
    // MÖGÉ állítjuk (egy lassabb alkalmazás-hoszt szimulálva), a régi
    // `Date::now()`-t író `reopen()` a `fiscal_documents_reopened_after_
    // created` CHECK-en bukott volna — a rögzített `reopened_at` a sor
    // saját `created_at`-jánál korábbra esett volna.
    Queue::fake();
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    $fiscalId = app(FiscalIssuance::class)->issueFor($documentId);

    DB::table('fiscal_documents')->where('id', $fiscalId)->update(['state' => 'abandoned']);

    Carbon::setTestNow(Carbon::now()->subMinute());

    app(FiscalIssuance::class)->reopen($fiscalId, 'Indok', 'Teszt Operátor');

    $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();

    expect($row->reopened_at)->not->toBeNull()
        ->and(Carbon::parse((string) $row->reopened_at)->gte(Carbon::parse((string) $row->created_at)))->toBeTrue();
});

it('a MÁR PENDING sor visszanyitása is NYOMOT hagy', function () {
    // Nem hiba — de nem is semmi. Egy ember lefuttatott egy szándékos
    // parancsot indokkal és névvel; a `was` mondja meg, hogy a sor nem mozdult.
    Queue::fake();
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);
    $fiscalId = (string) DB::table('fiscal_documents')->where('kind', 'invoice')->value('id');

    DB::table('fiscal_documents')->where('id', $fiscalId)->update(['state' => 'pending']);

    app(FiscalIssuance::class)->reopen($fiscalId, 'Már nyitva volt', 'Teszt Operátor');

    $audit = DB::table('audit_logs')->where('action', 'fiscal_document.reopened')->first();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $audit->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['was'])->toBe('pending');
});

it('egy VÁRATLAN hiba üzenete NEM kerül a nyolcéves nyomba — csak az osztálya', function () {
    // A `fiscal_document_attempts` nem napló, ami kilencven nap alatt
    // elgurul: a bizonylatokkal együtt nyolc évig áll, és a migráció szerint
    // ez az, amivel egy adóvita megválaszolható.
    //
    // A kérés összeállítása vevő- és bizonylat-olvasásokon megy át, tehát egy
    // `QueryException` bármelyikből a TELJES SQL-t hozza a behelyettesített
    // kötésekkel — egy vevő nevével, címével, adószámával. A fájl kétszer is
    // kimondja, hogy ez nem mehet oda; a szándékos elutasítások üzenete
    // viszont pont oda való, mert olvasásra íródott.
    //
    // A kettőt csak TÍPUS választja el: a `QueryException` maga is
    // `RuntimeException`.
    correcting_invoicer();

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);

    $customers = Mockery::mock(Customers::class);
    $customers->shouldReceive('find')->andThrow(
        new RuntimeException('select * from "customers" where "name" = "Titkos Vevő Kft."')
    );

    app()->instance(Customers::class, $customers);
    app()->forgetInstance(FiscalIssuance::class);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RuntimeException::class);

    // ENNEK a bizonylatnak a kísérlete, nem „a legutóbbi". Az óra a
    // tesztekben áll, tehát `created_at` szerint rendezve a válasz egy másik
    // teszt sorára is eshet — ugyanaz a lecke, amit az outbox-eseményeknél
    // egyszer már megtanultam.
    $fiscalId = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('id');
    $attempt = DB::table('fiscal_document_attempts')->where('fiscal_document_id', $fiscalId)->first();

    expect((string) $attempt->error_message)->toBe(RuntimeException::class)
        ->and((string) $attempt->error_message)->not->toContain('Titkos Vevő');
});

it('egy SZÁNDÉKOS elutasítás üzenete VISZONT megmarad — az olvasásra íródott', function () {
    // A párja. Ha mindkettőt osztálynévre cserélnénk, a nyom azt mondaná, hogy
    // „RequestNotBuildable", és nem azt, MELYIK előfeltétel hiányzott.
    correcting_invoicer(fn (object $request): FiscalDocumentResult => new FiscalDocumentResult(
        kind: FiscalDocumentKind::Invoice,
        externalId: 'NULL-EXT-1', number: 'NULL-INV-0001', isFiscal: false, navStatus: 'not_reported',
    ));

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    $creditId = credit_of($documentId, 5_000);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(RequestNotBuildable::class);

    $fiscalId = DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('id');
    $attempt = DB::table('fiscal_document_attempts')->where('fiscal_document_id', $fiscalId)->first();

    expect((string) $attempt->error_message)->toContain('no issued fiscal invoice')
        ->and((string) $attempt->error_code)->toBe('request_not_buildable');
});

it('a VISSZANYITOTT sztornó VÉGIG megy — ez az egész parancs értelme', function () {
    // A hatodik kör blokkolója, végigjátszva. Az elutasítás üzenete szó
    // szerint ezt az eljárást írja elő: nézd meg a szolgáltatónál, hogy van-e
    // sztornó, aztán nyisd vissza. Aki követte, hurokba futott.
    //
    // A visszanyitás szándékosan MEGTARTJA az `attempts`-et, tehát a
    // visszanyitott kísérlet mindig legalább a második — a visszakérdezés
    // ágára megy, nem talál semmit (pontosan azt, amit az operátor
    // megállapított), és UGYANAZZAL a kóddal utasít el újra. Az egyetlen
    // kimenet a plafon volt, ami nem feloldás, csak másik zsákutca.
    //
    // A fogalmi hiba: az `attempts` egy ÚJRAPRÓBÁLKOZÁSI KERET, nem a
    // történet. A történet a `fiscal_document_attempts`. Amit az ember
    // hozzáad, az egy TÉNY, amit a rendszer nem tudott megszerezni magának —
    // és annak saját helye lett.
    // A `reopen()` munkát is indít, és a sync driver azonnal lefuttatná —
    // itt viszont a LÉPÉSEKET akarjuk mérni, egyenként. A dispatch tényét a
    // „VISSZANYITÁS MUNKÁT is indít" teszt méri.
    Queue::fake();

    $stornoAttempts = 0;

    correcting_invoicer(function (object $request) use (&$stornoAttempts): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            $stornoAttempts++;

            if ($stornoAttempts === 1) {
                throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
            }

            return new FiscalDocumentResult(
                kind: FiscalDocumentKind::Storno,
                externalId: 'EXT-ST', number: '2026-S-1', isFiscal: true, navStatus: 'not_reported',
            );
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1', number: '2026-A-1', isFiscal: true, navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    // 1. Az első sztornó időtúllépést kap.
    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    // 2. A második kísérlet visszakérdez, nem talál, és MEGÁLL — helyesen.
    app(FiscalIssuance::class)->correctFor($creditId);

    $fiscalId = (string) DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('id');

    expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('last_error_code'))
        ->toBe('storno_outcome_unknown');

    // 3. Az operátor megnézi a szolgáltatónál: NINCS sztornó. Visszanyitja.
    app(FiscalIssuance::class)->reopen($fiscalId, 'A szolgáltatónál nincs sztornó, ellenőrizve', 'Kovács Anna');

    // 4. És a job MOST már elküldi. Ez az az állítás, ami az előző alakban
    //    hamis volt.
    app(FiscalIssuance::class)->correctFor($creditId);

    $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-S-1')
        // A felhatalmazás ELFOGYOTT: egy küldésre szólt, nem állandó
        // engedélyre, hogy sztornót újraküldjünk.
        ->and($row->outcome_established_at)->toBeNull();
});

it('az EMBERI MEGÁLLAPÍTÁS egyetlen küldésre szól, nem állandó engedélyre', function () {
    // Ha a küldés után is állna, minden későbbi bizonytalanság újraküldést
    // engedne — pontosan az, amit a sztornó-ág megtiltani hivatott.
    Queue::fake();

    correcting_invoicer(function (object $request): FiscalDocumentResult {
        if ($request instanceof StornoRequest) {
            throw InvoicerUnavailable::because('a szolgáltató nem válaszolt');
        }

        return new FiscalDocumentResult(
            kind: FiscalDocumentKind::Invoice,
            externalId: 'EXT-1', number: '2026-A-1', isFiscal: true, navStatus: 'not_reported',
        );
    });

    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 12_700);

    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);
    app(FiscalIssuance::class)->correctFor($creditId);

    $fiscalId = (string) DB::table('fiscal_documents')->where('billing_document_credit_id', $creditId)->value('id');

    app(FiscalIssuance::class)->reopen($fiscalId, 'Ellenőrizve', 'Kovács Anna');

    // A felhatalmazott küldés megtörténik — és megint nincs válasz.
    expect(fn () => app(FiscalIssuance::class)->correctFor($creditId))->toThrow(InvoicerUnavailable::class);

    // A KÖVETKEZŐ kísérlet már megint megáll: a rendszer ismét nem tudja,
    // mi van a szolgáltatónál.
    app(FiscalIssuance::class)->correctFor($creditId);

    expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('last_error_code'))
        ->toBe('storno_outcome_unknown');
});

it('CÍM NÉLKÜLI vevőre nem állítunk ki — a séma követeli, az elutasítás végleges', function () {
    // A szolgáltató XSD-je az irányítószámot, a települést és az utcát
    // KÖTELEZŐVÉ teszi, és egy elutasítást soha nem próbálunk újra. Enélkül a
    // hiba a szolgáltatónál derülne ki, egy hibakóddal, ami a vevőre mutat —
    // ahelyett, hogy arra, hogy senki nem rögzítette, hol van.
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);

    // A cím elvétele: a profil marad, a hivatkozott sor tűnik el.
    DB::table('customer_billing_profiles')
        ->where('customer_id', DB::table('billing_documents')->where('id', $documentId)->value('customer_id'))
        ->update(['billing_address_id' => null]);

    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class, 'no complete billing address');
});

it('a HIÁNYOS cím ugyanúgy nem elég, mint a hiányzó', function () {
    // Egy ország önmagában elég az adódöntéshez, és nem elég egy bizonylathoz.
    // A kettőt külön kell tudni.
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    $customerId = DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    DB::table('addresses')->where('customer_id', $customerId)->update([
        'postal_code' => null, 'city' => null, 'line1' => null,
    ]);

    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class, 'no complete billing address');
});

it('a FORDÍTOTT ADÓZÁS saját kódot kap, nem nulla százalékot', function () {
    // `0` azt állítaná, hogy a teljesítés itt adózik, nulla kulccsal. A
    // fordított adózás azt mondja, hogy nem itt adózik — két különböző
    // állítás egy adóhatóságnak, és a különbséget az összegekből nem lehet
    // visszafejteni: mindkettő nulla ÁFA.
    $invoicer = correcting_invoicer();

    // Saját determináció, mert a tábla APPEND-ONLY: egy meghozott
    // adódöntést nem lehet átírni, és ez helyes — amit egy bizonylat mondott,
    // az nem változhat utólag.
    $documentId = test()->createFinalizableDocument(
        test()->tenant->id, 10_000, 0, withTaxDetermination: false,
    );

    DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'treatment' => 'reverse_charge',
        'place_of_supply' => 'DE',
        'rate_bps' => 0,
        'tax_rate_id' => null,
        'reference' => 'Áfa tv. 37. §',
        'grounds' => 'verified_vat_number',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->documents->finalize($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    // A kód KONFIGURÁCIÓBÓL jön, nem egy itt írt leképzésből: ezek adószabályok,
    // és a szolgáltató nem publikál értékkészletet. Az alapérték legjobb tudás
    // szerinti és NINCS megerősítve — a #3 külön tételként hordozza.
    expect($invoicer->lastInvoice?->amounts->rate)->toBe('EUFAD37')
        // A jogalap MAGYARUL, a jogszabályhelyre hivatkozva — és nem a belső
        // enum-címke („reverse charge"), ami eddig rákerült volna a vevőnek
        // kiküldött, NAV felé bejelentett bizonylatra.
        ->and($invoicer->lastInvoice?->taxReference)->toBe('Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)')
        // És a bizonylat kimondja, hogy NEM magyar áfát tartalmaz: enélkül az
        // Online Számlába magyar áfás számlaként menne fel.
        ->and($invoicer->lastInvoice?->outsideHungarianVat)->toBeTrue();
});

it('a TÖRT SZÁZALÉKOS kulcsot NEM csonkítja — megáll', function () {
    // Az `intdiv` némán rosszat adott: Írország 13,5%-a 1350 bázispont, amiből
    // „13" lett — egy olyan bizonylaton, aminek az ÁFA-összege 13,5%. És mivel
    // a szolgáltató semmit nem számol, mindkettőt kiállította volna: egy
    // önmagával ellentmondó, adóhatóságnak beküldött okirat.
    //
    // Ezek valódi, hatályos EU-s kulcsok, és OSS-en át elérhetők. A mutáció,
    // amit a reviewer futtatott (`intdiv` → `round`), túlélt: a csonkolásra
    // nem volt teszt.
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(
        test()->tenant->id, 11_350, 1_350, withTaxDetermination: false,
    );

    DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'treatment' => 'oss',
        'place_of_supply' => 'IE',
        'rate_bps' => 1_350,
        // A SAJÁT kulcsa, kimondva. Az első alakom a HU sort kereste ki, ami
        // csak azért volt ott, mert egy korábbi teszt fixtúrája átszivárgott a
        // tulajdonosi kapcsolaton — ez a teszt tehát a szivárgástól függött, és
        // önmagában futtatva üres uuid-vel hasalt el. Egy 13,5%-os
        // determináció amúgy is ír kulcsra hivatkozik, nem magyarra.
        'tax_rate_id' => $this->loadTaxRate('IE', 'standard', 1_350),
        'reference' => '',
        'grounds' => 'evidence',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->documents->finalize($documentId);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class, 'whole-percent');
});

it('az EMBERI ELBÍRÁLÁSRA váró bizonylatot NEM állítjuk ki', function () {
    // Egy determináció, ami azt mondja: „nem tudtam eldönteni, nézze meg egy
    // ember". A `rate_bps` ilyenkor nulla, és a korábbi alak ebből `afakulcs=0`-t
    // csinált — vagyis POZITÍV állítást tett a NAV felé: belföldi teljesítés,
    // nulla százalék. Nem hiányzó adat, hanem HAMIS adat egy sorszámozott
    // bizonylaton, amit csak sztornóval lehet visszacsinálni.
    //
    // Sem a Billing, sem az Invoicing nem hivatkozott sehol a `ManualReview`-ra.
    correcting_invoicer();

    $documentId = test()->createFinalizableDocument(
        test()->tenant->id, 10_000, 0, withTaxDetermination: false,
    );

    DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'treatment' => 'manual_review',
        'place_of_supply' => null,
        'rate_bps' => 0,
        'tax_rate_id' => null,
        'reference' => '',
        'review_reason' => 'contradicting_evidence',
        'grounds' => null,
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Since #73 the document does not get this far: finalising it is refused.
    expect(fn () => $this->documents->finalize($documentId))
        ->toThrow(InvalidArgumentException::class, 'no decided tax determination');

    // And the invoicer's own guard stays, for a document that reached `open`
    // some other way — defence in depth, not the only line.
    DB::table('billing_documents')->where('id', $documentId)->update(['status' => 'open', 'finalized_at' => now()]);

    expect(fn () => app(FiscalIssuance::class)->issueFor($documentId))
        ->toThrow(RequestNotBuildable::class, 'awaiting human review');
});

it('a BELSŐ ENUM-CÍMKE soha nem kerül a bizonylatra', function () {
    // A `TaxTreatment::reference()` belső, ANGOL címkéket ad — „domestic vat",
    // „reverse charge" —, és az előző alak ezeket nyomtatta a `megjegyzes`
    // mezőbe. Minden magyar számlára rákerült volna, hogy „domestic vat", a
    // fordított adózásúra pedig az, hogy „reverse charge", miközben az Áfa tv.
    // 169. § n) a „fordított adózás" kifejezést kívánja.
    //
    // A tesztek ezt tökéletesen elfedték: a fixtúra üres `reference`-t írt, a
    // kézi teszt pedig olyan értékre asszertált, amit az éles kód soha nem
    // állít elő. **Egy fixtúra, ami más okból zöld.**
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();

    expect($invoicer->lastInvoice?->taxReference)->toBeNull();

    foreach (['domestic vat', 'reverse charge', 'oss', 'outside scope'] as $label) {
        expect((string) $invoicer->lastInvoice?->taxReference)->not->toContain($label);
    }
});

/**
 * The ledger books a correction only against a booked document (HUMAN-QUEUE
 * #70): the relay publishes to every listener, and without this the ledger's
 * listener — rightly — sends a credit note for an unbooked document back to
 * be retried.
 */
function fiscal_correction_book_finalisation(string $documentId): void
{
    app(PostLedgerEntries::class)->handle(new OutboxEvent(
        'billing_document.finalized',
        ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF'],
        FinalizedEvent::idFor($documentId),
        test()->tenant->id,
    ));
}

<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Invoicing\Application\CorrectFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
    $this->context->bind($this->tenant->id);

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
        ->and($sent->correctedAmount->amountMinor)->toBe(5_000)
        ->and($sent->reason)->toBe('Részleges visszatérítés')
        ->and($sent->buyerName)->toBe('Teszt Ügyfél');
});

it('a HELYESBÍTŐ az eredeti TELJESÍTÉS napjára szól, nem a maira', function () {
    // Egy helyesbítő ahhoz az időszakhoz tartozik, amihez a teljesítés — a
    // mai napra dátumozva olyan hónapba kerülne, aminek semmi köze hozzá.
    $invoicer = correcting_invoicer();
    $documentId = invoiced_document();
    $creditId = credit_of($documentId, 5_000);

    app(FiscalIssuance::class)->correctFor($creditId);

    $expected = $this->documents->find($documentId)->periodEnd->toDateString();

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

it('egy KORREKCIÓ csak helyesbítőre hivatkozhat, és minden más fajta EGYIKRE SEM', function () {
    // A két tény egy kényszerben: a séma nem sodródhat el úgy, hogy egy
    // korrekció ne mondja meg, mit korrigál — vagy hogy egy SZÁMLA azt mondja.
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
        ->and(fn () => DB::transaction(fn () => $insert('storno', $creditId)))->toThrow(QueryException::class);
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

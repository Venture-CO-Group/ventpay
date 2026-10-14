<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13.4: a kiállított bizonylat PDF-je archiválódik.
 *
 * A kérdés nem az, hogy le tudjuk-e tölteni, hanem hogy a letöltés HIBÁJA mit
 * ronthat el. A számla ilyenkor már létezik: van sorszáma, a szolgáltatónál
 * kiállítva, az adóhatóság felé bejelentve. Ha az archiválás visszavonná a
 * kiállítást, a következő kör egy MÁSODIK számlát kérne ugyanarra a
 * teljesítésre — és a PDF egy letölthető fájl, a sorszám nem.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function archiving_invoicer(Closure $onIssue, Closure $onFetchPdf): ScriptedInvoicer
{
    $invoicer = new ScriptedInvoicer($onIssue, $onFetchPdf);

    app()->instance(Invoicer::class, $invoicer);
    app()->forgetInstance(FiscalIssuance::class);

    return $invoicer;
}

function archiving_issued(string $number = '2026-A-1'): FiscalDocumentResult
{
    return new FiscalDocumentResult(
        externalId: $number,
        number: $number,
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: null,
        navStatus: 'reported',
    );
}

it('a kiállított számla PDF-je archiválódik, és a hivatkozás a sorhoz kerül', function () {
    archiving_invoicer(
        fn () => archiving_issued(),
        fn () => new PdfResult('%PDF-1.4 számla'),
    );

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{state: string, pdf_reference: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and($row->pdf_reference)->not->toBeNull();

    Storage::disk('local')->assertExists((string) $row->pdf_reference);
});

it('a PDF letöltésének hibája NEM vonja vissza a kiállítást', function () {
    // A számla megvan: sorszáma van, a szolgáltatónál kiállítva. Ha ez a sor
    // visszaesne pendingbe, a retry egy MÁSODIK számlát kérne ugyanarra a
    // teljesítésre.
    archiving_invoicer(
        fn () => archiving_issued('2026-A-2'),
        fn () => throw InvoicerUnavailable::because('a PDF-végpont nem válaszol'),
    );

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{state: string, number: string, pdf_reference: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-2')
        ->and($row->pdf_reference)->toBeNull();
});

it('a hiányzó PDF nyomot hagy — nem csendben marad el', function () {
    Log::spy();

    archiving_invoicer(
        fn () => archiving_issued('2026-A-3'),
        fn () => throw InvoicerUnavailable::because('nincs PDF'),
    );

    app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    Log::shouldHaveReceived('warning')->withArgs(
        fn (string $message): bool => str_contains($message, 'PDF')
    );
});

it('a szolgáltató hibaoldala nem kerül be számlaként', function () {
    // 200-as válasz, HTML tartalom. Archiválva nyolc évig egy hibaoldalt
    // őriznénk számla néven — az archívum üres marad, és ez látszik.
    archiving_invoicer(
        fn () => archiving_issued('2026-A-4'),
        fn () => new PdfResult('<html>Hiba</html>'),
    );

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{state: string, pdf_reference: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and($row->pdf_reference)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('a már archivált PDF-et nem tölti le újra', function () {
    // Ismételt hívás: a sor már kiállított, a PDF megvan. Egy újabb letöltés a
    // szolgáltató hívása lenne semmiért.
    $invoicer = archiving_invoicer(
        fn () => archiving_issued('2026-A-5'),
        fn () => new PdfResult('%PDF-1.4'),
    );

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    app(FiscalIssuance::class)->issueFor($documentId);
    app(FiscalIssuance::class)->issueFor($documentId);

    expect($invoicer->pdfFetches)->toBe(1);
});

it('a hiányzó PDF-et a következő kör felveszi', function () {
    // A számla kiállítva, a fájl nem jött meg. Egy újabb kérés a
    // SZOLGÁLTATÓTÓL nem lenne szabad, hogy második számlát csináljon — de a
    // fájlt le kell tölteni, mert az archívum enélkül hiányos.
    $failing = true;

    $invoicer = archiving_invoicer(
        fn () => archiving_issued('2026-A-6'),
        function () use (&$failing) {
            if ($failing) {
                throw InvoicerUnavailable::because('a PDF-végpont nem válaszol');
            }

            return new PdfResult('%PDF-1.4 megjött');
        },
    );

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = app(FiscalIssuance::class)->issueFor($documentId);

    expect(DB::table('fiscal_documents')->where('id', $id)->value('pdf_reference'))->toBeNull();

    $failing = false;
    app(FiscalIssuance::class)->issueFor($documentId);

    /** @var object{state: string, number: string, pdf_reference: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->pdf_reference)->not->toBeNull()
        // És a szolgáltatót számláért nem kérdeztük újra: a sor már kiállított.
        ->and($row->number)->toBe('2026-A-6')
        ->and($invoicer->pdfFetches)->toBe(2);

    expect(Storage::disk('local')->get((string) $row->pdf_reference))->toBe('%PDF-1.4 megjött');
});

it('a bekötetlen ventVault HANGOSABB hiba — nem a szolgáltatóé', function () {
    // VENTVAULT_ENABLED=true, de nincs mögötte vault. Ezt nem oldja meg a
    // következő próbálkozás: telepítési hiba, nem kimaradás.
    Log::spy();

    archiving_invoicer(
        fn () => archiving_issued('2026-A-7'),
        fn () => new PdfResult('%PDF-1.4'),
    );

    config()->set('ventpay.family.ventvault_enabled', true);

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{state: string, pdf_reference: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    // A számla ettől még kiállt: a sorszám létezik, és egy fájl hiánya nem
    // teheti kétségessé.
    expect($row->state)->toBe('issued')
        ->and($row->pdf_reference)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message): bool => str_contains($message, 'PDF')
    );
});

it('a PDF-et a SZOLGÁLTATÓ azonosítójával kéri, nem a mi UUID-nkkel', function () {
    // A belső azonosítót a szolgáltató nem ismeri: a letöltés vagy elutasítás,
    // vagy — rosszabb — valaki más dokumentuma.
    $invoicer = archiving_invoicer(
        fn () => archiving_issued('2026-A-8'),
        fn () => new PdfResult('%PDF-1.4'),
    );

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    expect($invoicer->pdfRequestedFor)->toBe(['2026-A-8'])
        ->and($invoicer->pdfRequestedFor)->not->toContain($id);
});

it('az archiválás hibája a SORON is látszik, nem csak a naplóban', function () {
    // Egy naplósor elgörög. Ha minden számla PDF-je hiányzik, azt egy
    // lekérdezésnek meg kell tudnia mutatni.
    archiving_invoicer(
        fn () => archiving_issued('2026-A-9'),
        fn () => throw InvoicerUnavailable::because('a PDF-végpont nem válaszol'),
    );

    $id = app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    /** @var object{pdf_reference: ?string, last_archive_error: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->pdf_reference)->toBeNull()
        ->and($row->last_archive_error)->not->toBeNull();
});

it('a sikeres archiválás TÖRLI a korábbi hibát', function () {
    $failing = true;

    archiving_invoicer(
        fn () => archiving_issued('2026-A-10'),
        function () use (&$failing) {
            if ($failing) {
                throw InvoicerUnavailable::because('nem válaszol');
            }

            return new PdfResult('%PDF-1.4');
        },
    );

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $id = app(FiscalIssuance::class)->issueFor($documentId);

    $failing = false;
    app(FiscalIssuance::class)->issueFor($documentId);

    /** @var object{pdf_reference: ?string, last_archive_error: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->pdf_reference)->not->toBeNull()
        // Különben egy rég megoldott hiba örökre ott marad a soron.
        ->and($row->last_archive_error)->toBeNull();
});

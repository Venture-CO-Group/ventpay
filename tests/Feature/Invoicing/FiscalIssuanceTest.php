<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13.2: a bizonylat véglegesítése fiskális kiállítást INDÍT, de
 * nem vár rá. A kettő külön életciklus — egy szolgáltatói kimaradás nem
 * állíthatja meg a bevételt, és egy kártyahiba nem hagyhat számlázatlan
 * teljesítést.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->accountId = (string) Str::uuid();

    DB::table('invoicer_accounts')->insert([
        'id' => $this->accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->issuance = app(FiscalIssuance::class);
});

/**
 * Egy invoicer, ami azt teszi, amit mondunk neki.
 */
function invoicer_that(callable $behaviour): void
{
    app()->instance(Invoicer::class, new class($behaviour) implements Invoicer
    {
        public function __construct(private $behaviour) {}

        public function capabilities(): InvoicerCapabilities
        {
            return new InvoicerCapabilities(['storno', 'correction']);
        }

        public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
        {
            return ($this->behaviour)($request);
        }

        public function storno(StornoRequest $request): FiscalDocumentResult
        {
            return ($this->behaviour)($request);
        }

        public function correct(CorrectionRequest $request): FiscalDocumentResult
        {
            return ($this->behaviour)($request);
        }

        public function proforma(ProformaRequest $request): FiscalDocumentResult
        {
            return ($this->behaviour)($request);
        }

        public function receipt(ReceiptRequest $request): FiscalDocumentResult
        {
            return ($this->behaviour)($request);
        }

        public function fetchPdf(string $externalId): PdfResult
        {
            return new PdfResult('%PDF-1.4');
        }
    });

    app()->forgetInstance(FiscalIssuance::class);
    test()->issuance = app(FiscalIssuance::class);
}

function issued_result(string $number = '2026-A-1'): FiscalDocumentResult
{
    return new FiscalDocumentResult(
        externalId: $number,
        number: $number,
        kind: FiscalDocumentKind::Invoice,
        isFiscal: true,
        pdf: new PdfResult('%PDF-1.4 teszt'),
        navStatus: 'reported',
    );
}

it('a sikeres kiállítás sorszámmal és NAV-státusszal rögzül', function () {
    invoicer_that(fn () => issued_result());

    $documentId = $this->createBillingDocument($this->tenant->id);
    $id = $this->issuance->issueFor($documentId);

    /** @var object{state: string, number: string, external_id: string, nav_status: string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-1')
        ->and($row->external_id)->toBe('2026-A-1')
        // Amit a szolgáltató mondott, szó szerint. ventPay nem hív NAV-ot.
        ->and($row->nav_status)->toBe('reported');
});

it('MINDEN kísérlet sort hagy — a sikeres is', function () {
    invoicer_that(fn () => issued_result());

    $id = $this->issuance->issueFor($this->createBillingDocument($this->tenant->id));

    /** @var object{attempt: int, outcome: string, payload_digest: string} $attempt */
    $attempt = DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->first();

    expect((int) $attempt->attempt)->toBe(1)
        ->and($attempt->outcome)->toBe('issued')
        ->and($attempt->payload_digest)->toHaveLength(64);
});

it('a KIMARADÁS pending állapotban hagyja, és újrapróbálható', function () {
    // A szolgáltató nem válaszol: a dokumentum vár, a kulcs ugyanaz marad.
    invoicer_that(fn () => throw InvoicerUnavailable::because('teszt'));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $id = $this->issuance->issueFor($documentId);

    /** @var object{state: string, attempts: int, number: ?string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('pending')
        ->and((int) $row->attempts)->toBe(1)
        ->and($row->number)->toBeNull();

    // Másodszorra sikerül — UGYANAZ a sor, ugyanaz a kulcs.
    invoicer_that(fn () => issued_result());

    expect($this->issuance->issueFor($documentId))->toBe($id);

    expect(DB::table('fiscal_documents')->where('id', $id)->value('state'))->toBe('issued')
        ->and(DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->count())->toBe(2);
});

it('az ELUTASÍTÁS failed állapotba visz, és NEM próbálja újra', function () {
    // A szolgáltató megértette és visszautasította: ugyanazt küldve ugyanazt
    // kapnánk. A dokumentum emberre vár, nem újabb körre.
    invoicer_that(fn () => throw InvoicerRejected::withCode('54'));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $id = $this->issuance->issueFor($documentId);

    /** @var object{state: string, last_error_code: string} $row */
    $row = DB::table('fiscal_documents')->where('id', $id)->first();

    expect($row->state)->toBe('failed')
        ->and($row->last_error_code)->toBe('54');

    // Újrahívva sem próbálkozik: a failed nem pending.
    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect($this->issuance->issueFor($documentId))->toBe($id);
    expect(DB::table('fiscal_document_attempts')->where('fiscal_document_id', $id)->count())->toBe(1);
});

it('a MÁR KIÁLLÍTOTT bizonylatot nem állítja ki újra', function () {
    invoicer_that(fn () => issued_result());

    $documentId = $this->createBillingDocument($this->tenant->id);
    $id = $this->issuance->issueFor($documentId);

    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect($this->issuance->issueFor($documentId))->toBe($id);
    expect(DB::table('fiscal_documents')->count())->toBe(1);
});

it('az idempotencia-kulcs a BIZONYLATBÓL származik, nem véletlenből', function () {
    // Egy megismételt job ugyanazt a kulcsot küldi, tehát a szolgáltató a
    // meglévő számlát adja vissza — nem állít ki egy másodikat.
    $keys = [];

    invoicer_that(function (IssueInvoiceRequest $request) use (&$keys) {
        $keys[] = $request->idempotencyKey;

        throw InvoicerUnavailable::because('teszt');
    });

    $documentId = $this->createBillingDocument($this->tenant->id);

    $this->issuance->issueFor($documentId);
    $this->issuance->issueFor($documentId);

    expect($keys)->toHaveCount(2)
        ->and($keys[0])->toBe($keys[1])
        ->and($keys[0])->not->toBeEmpty();
});

it('a kiállítás NEM blokkolja a fizetést — a bizonylat állapota változatlan', function () {
    // Spec 13.2 kritikus szabálya. A fiskális kudarc a fiskális táblában marad.
    invoicer_that(fn () => throw InvoicerRejected::withCode('54'));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $before = DB::table('billing_documents')->where('id', $documentId)->value('status');

    $this->issuance->issueFor($documentId);

    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe($before);
});

it('aktív invoicer fiók nélkül nem kezd bele', function () {
    DB::table('invoicer_accounts')->where('id', $this->accountId)->update(['active' => false]);

    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    expect(fn () => $this->issuance->issueFor($this->createBillingDocument($this->tenant->id)))
        ->toThrow(RuntimeException::class);

    expect(DB::table('fiscal_documents')->count())->toBe(0);
});

it('vevő NÉV nélkül nem kér számlát', function () {
    // Üres névvel a szolgáltató elutasít, az elutasítást pedig sosem próbáljuk
    // újra — a dokumentum failed állapotban ülne egy olyan hibakóddal, ami
    // ránk mutat, nem rájuk.
    invoicer_that(fn () => throw new RuntimeException('ezt nem szabad meghívni'));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');

    DB::table('customers')->where('id', $customerId)->update(['name' => '  ']);

    expect(fn () => $this->issuance->issueFor($documentId))
        ->toThrow(RuntimeException::class, 'needs a buyer');
});

it('a TELJESÍTÉS dátuma a periódus vége, nem a mai nap', function () {
    // Egy augusztusban véglegesített, júliusi periódusra szóló bizonylat
    // júliusban teljesült. A teljesítési dátum adóügyi állítás.
    $seen = null;

    invoicer_that(function (IssueInvoiceRequest $request) use (&$seen) {
        $seen = $request->fulfilmentDate;

        return issued_result();
    });

    $documentId = $this->createBillingDocument($this->tenant->id);
    $periodEnd = (string) DB::table('billing_documents')->where('id', $documentId)->value('period_end');

    $this->issuance->issueFor($documentId);

    expect($seen)->toBe(substr($periodEnd, 0, 10));
});

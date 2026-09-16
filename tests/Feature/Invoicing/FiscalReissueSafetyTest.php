<?php

declare(strict_types=1);

use App\Modules\Invoicing\Application\IssueFiscalDocument;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Egy teljesítésre EGY számla — akkor is, ha a vonal megszakadt.
 *
 * A negyedik tiltás azt mondja ki a fizetésre, ami itt a számlázásra igaz: a
 * szolgáltató válaszának hiánya nem információ. Egy harminc másodperces
 * időtúllépés után a számla lehet, hogy kiállt, és a rendszer nem tudja. Aki
 * ilyenkor egyszerűen újraküldi a kérést, az a szolgáltató jóindulatára bízza,
 * hogy nem lesz belőle két valódi, NAV-hoz bejelentett számla.
 *
 * Az idempotencia-kulcs kimegy — de hogy ez a szolgáltató deduplikál-e rá,
 * nyitott kérdés (#3). Amit a ventPay a SAJÁT kezében tart: VISSZAKÉRDEZ,
 * mielőtt újra kérne.
 */
beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);
});

function reissue_result(string $number): FiscalDocumentResult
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

function reissue_invoicer(ScriptedInvoicer $invoicer): ScriptedInvoicer
{
    app()->instance(Invoicer::class, $invoicer);
    app()->forgetInstance(FiscalIssuance::class);

    return $invoicer;
}

it('a kimaradás UTÁN visszakérdez, és nem kér második számlát', function () {
    // Az első kérés időtúllépéssel halt meg — de a szolgáltatónál kiállt.
    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('időtúllépés'),
        fn () => new PdfResult('%PDF-1.4'),
        fn (string $reference): ?FiscalDocumentResult => reissue_result('2026-A-100'),
    ));

    $documentId = $this->createBillingDocument($this->tenant->id);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (InvoicerUnavailable) {
        // Az első kör kimaradással zár, és ezt a sorra bízza.
    }

    app(FiscalIssuance::class)->issueFor($documentId);

    /** @var object{state: string, number: string} $row */
    $row = DB::table('fiscal_documents')->where('billing_document_id', $documentId)->first();

    expect($row->state)->toBe('issued')
        ->and($row->number)->toBe('2026-A-100')
        // A lényeg: a MÁSODIK körben nem kértünk új számlát. Ha kértünk volna,
        // két valódi bizonylat állna egy teljesítésre.
        ->and($invoicer->issueCalls)->toBe(1)
        ->and($invoicer->lookups)->toBe(1);
});

it('ha a szolgáltatónál sincs, akkor kér — a visszakérdezés nem bénítja meg', function () {
    $issued = false;

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        function () use (&$issued) {
            if (! $issued) {
                $issued = true;
                throw InvoicerUnavailable::because('időtúllépés');
            }

            return reissue_result('2026-A-101');
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id);

    try {
        app(FiscalIssuance::class)->issueFor($documentId);
    } catch (InvoicerUnavailable) {
    }

    app(FiscalIssuance::class)->issueFor($documentId);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('issued')
        ->and($invoicer->issueCalls)->toBe(2)
        ->and($invoicer->lookups)->toBe(1);
});

it('az ELSŐ kérés előtt nem kérdez vissza — nincs mit keresni', function () {
    // A visszakérdezés egy hívás a szolgáltatóhoz. Az első kísérlet előtt
    // biztosan nincs mit találni, és minden számla dupla hívása felesleges
    // terhelés a szolgáltatón.
    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        fn () => reissue_result('2026-A-102'),
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app(FiscalIssuance::class)->issueFor($this->createBillingDocument($this->tenant->id));

    expect($invoicer->lookups)->toBe(0)
        ->and($invoicer->issueCalls)->toBe(1);
});

it('két EGYIDEJŰ belépés ugyanarra a bizonylatra EGY számlát kér', function () {
    // A valódi eset: a véglegesítés eseménye kétszer jut el a sorra, vagy egy
    // kézi újraindítás fut bele egy már futó jobba. A szolgáltatói hívás
    // UTÁNI unique index nem véd — az már a második számla után robban.
    $documentId = $this->createBillingDocument($this->tenant->id);
    $reentered = false;

    $invoicer = reissue_invoicer(new ScriptedInvoicer(
        function () use (&$reentered, $documentId) {
            if (! $reentered) {
                $reentered = true;
                // Amíg az első hívás a szolgáltatónál jár, belép a második.
                app(FiscalIssuance::class)->issueFor($documentId);
            }

            return reissue_result('2026-A-'.random_int(1000, 9999));
        },
        fn () => new PdfResult('%PDF-1.4'),
        fn (): ?FiscalDocumentResult => null,
    ));

    app(FiscalIssuance::class)->issueFor($documentId);

    expect($invoicer->issueCalls)->toBe(1)
        ->and(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->count())->toBe(1);
});

it('a kimaradás a SORRA száll vissza — különben nincs újrapróbálás', function () {
    // A job az egyetlen hívó élesben. Ha az issueFor lenyeli a kimaradást és
    // normálisan visszatér, a job sikerrel zár, a queue nem próbálja újra, és
    // a bizonylat örökre pending marad — miközben a tries, a backoff és a
    // RetrySchedule mind halott kód.
    reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('a szolgáltató hallgat'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $job = new IssueFiscalDocument($this->tenant->id, $documentId);

    expect(fn () => app()->call([$job, 'handle']))->toThrow(InvoicerUnavailable::class);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('pending');
});

it('a FELADOTT dokumentum viszont nem száll vissza a sorra', function () {
    // A küszöb fölött nincs mit újrapróbálni: a queue-nak sikerrel kell
    // zárnia, különben a feladott sor a failed_jobs táblát tölti.
    reissue_invoicer(new ScriptedInvoicer(
        fn () => throw InvoicerUnavailable::because('a szolgáltató hallgat'),
        fn () => new PdfResult('%PDF'),
        fn (): ?FiscalDocumentResult => null,
    ));

    $documentId = $this->createBillingDocument($this->tenant->id);
    $max = (int) config('ventpay.invoicing.max_attempts');
    $job = new IssueFiscalDocument($this->tenant->id, $documentId);

    for ($i = 1; $i < $max; $i++) {
        try {
            app()->call([$job, 'handle']);
        } catch (InvoicerUnavailable) {
        }
    }

    // Az utolsó kísérlet feladja, és NEM dob.
    app()->call([$job, 'handle']);

    expect(DB::table('fiscal_documents')->where('billing_document_id', $documentId)->value('state'))
        ->toBe('abandoned');
});

it('ugyanarra a bizonylatra egyszerre egy job áll sorban', function () {
    $job = new IssueFiscalDocument('t-1', 'bd-1');

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->uniqueId())->toContain('bd-1')
        // A bérlő is benne: két bérlő azonos azonosítójú bizonylata két munka.
        ->and($job->uniqueId())->toContain('t-1');
});

<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedDocumentArchive;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * `ventpay:archive-pending-to-vault` (M6.6e) — moving what `PendingVaultArchive`
 * wrote, through whichever `DocumentArchive` is configured now, once one that is
 * not `PendingVaultArchive` itself exists.
 *
 * Every test that exercises `--force` binds a `ScriptedDocumentArchive`
 * directly (`app()->instance(DocumentArchive::class, …)`), never the real
 * `DocumentArchiveFactory`: the only driver name that factory accepts besides
 * `pending` is `ventvault`, and that one refuses unconditionally — ventVault
 * has no `/v1` API yet. The double is what stands in for the driver that does
 * not exist, so the command's own logic (read the old file, store it at the
 * new archive, repoint the row, discard the old copy) can be tested at all.
 */
function archive_account_for(string $tenantId): string
{
    $id = (string) Str::uuid();

    DB::table('invoicer_accounts')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/**
 * @return string the fiscal_document id
 */
function archive_fiscal_row(string $tenantId, string $documentId, string $accountId, string $pdfReference): string
{
    $id = (string) Str::uuid();

    DB::table('fiscal_documents')->insert([
        'id' => $id,
        'tenant_id' => $tenantId,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => $accountId,
        'kind' => 'invoice',
        'state' => 'issued',
        'external_id' => 'X-'.Str::random(6),
        'number' => '2026-A-'.random_int(1, 9999),
        'is_fiscal' => true,
        'idempotency_key' => 'k-'.Str::random(12),
        'issued_at' => now(),
        'pdf_reference' => $pdfReference,
        'attempts' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

beforeEach(function () {
    Storage::fake('local');

    $this->context = app(TenantContext::class);
    // The default, and the guard's own default: nothing here binds a driver
    // other than 'pending' unless a test explicitly says so.
    config()->set('ventpay.invoicing.archive.driver', 'pending');
});

it('driver=pending esetén elutasítja a futást, --force mellett is', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $reference = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-1', new PdfResult('%PDF-1.4 A'));
        archive_fiscal_row($tenant->id, $documentId, $account, $reference);

        return $reference;
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    Storage::disk('local')->assertExists($reference);

    $this->context->runFor($tenant->id, function () use ($reference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $reference)->exists())->toBeTrue();
    });
});

it('force nélkül (alapból) csak jelent, és semmit nem mozgat', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $reference = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-2', new PdfResult('%PDF-1.4 B'));
        archive_fiscal_row($tenant->id, $documentId, $account, $reference);

        return $reference;
    });

    $this->artisan('ventpay:archive-pending-to-vault')->assertSuccessful();

    expect($fake->storeCalls)->toBe(0);
    Storage::disk('local')->assertExists($reference);

    $this->context->runFor($tenant->id, function () use ($reference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $reference)->exists())->toBeTrue();
    });
});

it('--force ténylegesen átmozgatja a konfigurált archívumba, és a régi fájlt eltünteti', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $oldReference = app(PendingVaultArchive::class)->store('fd-3', new PdfResult('%PDF-1.4 C'));
        $fiscalId = archive_fiscal_row($tenant->id, $documentId, $account, $oldReference);

        return [$fiscalId, $oldReference];
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($fake->storeCalls)->toBe(1)
        ->and($fake->stored[0]['bytes'])->toBe('%PDF-1.4 C');

    Storage::disk('local')->assertMissing($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();

        expect($row->pdf_reference)->not->toBe($oldReference)
            ->and($row->pdf_reference)->not->toBeNull();
    });
});

it('idempotens: második futás nem mozgat újra semmit', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-4', new PdfResult('%PDF-1.4 D'));
        archive_fiscal_row($tenant->id, $documentId, $account, $reference);
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();
    expect($fake->storeCalls)->toBe(1);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();
    expect($fake->storeCalls)->toBe(1);
});

it('egy sikertelen mozgatás nem viszi el a helyi fájlt, és nem állítja meg a többi bérlőt', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    // A store() a FISKÁLIS SOR azonosítójával hívódik (a valódi
    // `DatabaseFiscalIssuance::archivePdf()`-fel egyezően), nem a
    // `PendingVaultArchive::store()`-nak adott logikai névvel — a szkript
    // ezért a tartalom alapján dönt, amit a teszt már ismer.
    $fake = new ScriptedDocumentArchive(onStore: function (string $id, PdfResult $pdf): string {
        if ($pdf->bytes === '%PDF-1.4 E') {
            throw new RuntimeException('a cél archívum elutasította');
        }

        return 'ventvault/'.$id.'.pdf';
    });
    app()->instance(DocumentArchive::class, $fake);

    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $badReference = $this->context->runFor($alpha->id, function () use ($alpha) {
        $account = archive_account_for($alpha->id);
        $documentId = $this->createBillingDocument($alpha->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-hibas', new PdfResult('%PDF-1.4 E'));
        archive_fiscal_row($alpha->id, $documentId, $account, $reference);

        return $reference;
    });

    $goodFiscalId = $this->context->runFor($beta->id, function () use ($beta) {
        $account = archive_account_for($beta->id);
        $documentId = $this->createBillingDocument($beta->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-jo', new PdfResult('%PDF-1.4 F'));

        return archive_fiscal_row($beta->id, $documentId, $account, $reference);
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    // Alpha maradt, ahogy volt.
    Storage::disk('local')->assertExists($badReference);
    $this->context->runFor($alpha->id, function () use ($badReference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $badReference)->exists())->toBeTrue();
    });

    // Beta viszont átment — a bérlő hibája a másikat nem állította meg.
    expect($fake->storeCalls)->toBe(2)
        ->and(collect($fake->stored)->pluck('id'))->toContain($goodFiscalId);
});

it('bérlő-elszigetelés: csak a saját bérlő sorait mozgatja', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $alphaFiscalId = $this->context->runFor($alpha->id, function () use ($alpha) {
        $account = archive_account_for($alpha->id);
        $documentId = $this->createBillingDocument($alpha->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-alpha', new PdfResult('%PDF-1.4 G'));

        return archive_fiscal_row($alpha->id, $documentId, $account, $reference);
    });

    $betaFiscalId = $this->context->runFor($beta->id, function () use ($beta) {
        $account = archive_account_for($beta->id);
        $documentId = $this->createBillingDocument($beta->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-beta', new PdfResult('%PDF-1.4 H'));

        return archive_fiscal_row($beta->id, $documentId, $account, $reference);
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($fake->storeCalls)->toBe(2)
        ->and(collect($fake->stored)->pluck('id')->sort()->values()->all())
        ->toBe(collect([$alphaFiscalId, $betaFiscalId])->sort()->values()->all());
});

it('sikeres mozgatás auditbejegyzést hagy', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $fiscalId = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-audit', new PdfResult('%PDF-1.4 I'));

        return archive_fiscal_row($tenant->id, $documentId, $account, $reference);
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    $this->context->runFor($tenant->id, function () use ($fiscalId) {
        expect(DB::table('audit_logs')
            ->where('resource_type', 'fiscal_document')
            ->where('resource_id', $fiscalId)
            ->where('action', 'fiscal_document.archived_to_vault')
            ->exists())->toBeTrue();
    });
});

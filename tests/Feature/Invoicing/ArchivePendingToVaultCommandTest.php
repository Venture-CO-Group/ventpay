<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Fiscal\FiscalArchiveLock;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 * new archive, verify the readback, repoint the row, discard the old copy)
 * can be tested at all.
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

    // Nem csak a SZÁM egyezik: mindegyik dokumentum a SAJÁT bérlőjéhez
    // kötve ment át — a `store()`-t a dublő a bérlő-kötés alatt kapta, nem
    // utólag, kötetlenül.
    $byId = collect($fake->stored)->keyBy('id');

    expect($byId[$alphaFiscalId]['tenant'])->toBe($alpha->id)
        ->and($byId[$betaFiscalId]['tenant'])->toBe($beta->id);
});

it('sikeres mozgatás auditbejegyzést hagy, from/to/driver mezőkkel', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-audit', new PdfResult('%PDF-1.4 I'));

        return [archive_fiscal_row($tenant->id, $documentId, $account, $reference), $reference];
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        $row = DB::table('audit_logs')
            ->where('resource_type', 'fiscal_document')
            ->where('resource_id', $fiscalId)
            ->where('action', 'fiscal_document.archived_to_vault')
            ->first();

        expect($row)->not->toBeNull();

        $changes = json_decode((string) $row->changes, true);

        expect($changes['from'])->toBe($oldReference)
            ->and($changes['to'])->toBe('ventvault/'.$fiscalId.'.pdf')
            ->and($changes['driver'])->toBe('ventvault');
    });
});

it('BLOCKER: retrieve() sikertelen (hiányzó helyi fájl) esetén store() nem hívódik, a sor változatlan', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $reference = 'ventvault-pending/'.$tenant->id.'/fd-hianyzik.pdf';

    $fiscalId = $this->context->runFor($tenant->id, function () use ($tenant, $reference) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        // NINCS ténylegesen fájl a hivatkozás mögött — a sor mégis rá mutat,
        // ahogy egy korábban (a helyi diszken kívül) eltűnt fájl esetén állna.
        return archive_fiscal_row($tenant->id, $documentId, $account, $reference);
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    expect($fake->storeCalls)->toBe(0);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $reference) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe($reference);
    });
});

it('BLOCKER: a discard() hibája után is sikeres a mozgatás — auditbejegyzés van, külön log üzenettel, nem "failed"', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-discard-hibas', new PdfResult('%PDF-1.4 J'));

        return [archive_fiscal_row($tenant->id, $documentId, $account, $reference), $reference];
    });

    // A discard() a PENDING archívumon hasal el — a mögötte lévő diszket egy
    // olyan másolat helyettesíti, ami mindent átenged, csak a delete()-et
    // nem: a helyi fájl marad, mintha a törlés elakadt volna.
    $realDisk = Storage::disk('local');
    $failingDelete = Mockery::mock(Filesystem::class);
    $failingDelete->shouldReceive('exists')->andReturnUsing(fn (string $path): bool => $realDisk->exists($path));
    $failingDelete->shouldReceive('get')->andReturnUsing(fn (string $path): ?string => $realDisk->get($path));
    $failingDelete->shouldReceive('delete')->andReturn(false);
    Storage::shouldReceive('disk')->with('local')->andReturn($failingDelete);

    Log::spy();

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();
        expect($row->pdf_reference)->not->toBe($oldReference);

        expect(DB::table('audit_logs')
            ->where('resource_type', 'fiscal_document')
            ->where('resource_id', $fiscalId)
            ->where('action', 'fiscal_document.archived_to_vault')
            ->exists())->toBeTrue();
    });

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'could not remove the local copy'))
        ->once();
});

it('Recovery: egy korábban ott ragadt (árva) helyi másolatot egy KÉSŐBBI futás eltünteti', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    // A helyzet, amit egy korábbi, elakadt discard() hagyna: a sor MÁR az
    // új archívumra mutat, de a determinisztikus helyi fájl még ott van.
    $localPath = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $fiscalId = archive_fiscal_row($tenant->id, $documentId, $account, 'ventvault/mar-athelyezve.pdf');
        $localPath = 'ventvault-pending/'.$tenant->id.'/'.$fiscalId.'.pdf';
        Storage::disk('local')->put($localPath, '%PDF-1.4 árva');

        return $localPath;
    });

    Storage::disk('local')->assertExists($localPath);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('1 orphaned local copy(ies) recovered.');

    Storage::disk('local')->assertMissing($localPath);
});

it('Recovery: force nélkül csak jelenti az árva helyi másolatot, nem törli', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $localPath = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $fiscalId = archive_fiscal_row($tenant->id, $documentId, $account, 'ventvault/mar-athelyezve.pdf');
        $localPath = 'ventvault-pending/'.$tenant->id.'/'.$fiscalId.'.pdf';
        Storage::disk('local')->put($localPath, '%PDF-1.4 árva');

        return $localPath;
    });

    $this->artisan('ventpay:archive-pending-to-vault')
        ->assertSuccessful()
        ->expectsOutputToContain('1 orphaned local copy(ies) would be recovered.');

    Storage::disk('local')->assertExists($localPath);
});

it('S2: CAS — ha a sort közben más módosítja, nem számít mozgatottnak és nem is sikertelen; a helyi fájl marad', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-cas', new PdfResult('%PDF-1.4 K'));

        return [archive_fiscal_row($tenant->id, $documentId, $account, $reference), $reference];
    });

    $fake = new ScriptedDocumentArchive(onStore: function (string $id) use ($tenant, $fiscalId): string {
        // Egy MÁSIK író — egy párhuzamos futás, vagy `ventpay:prune-fiscal`
        // — épp a store() és e parancs saját UPDATE-je közötti pillanatban
        // módosítja ugyanazt a sort.
        app(TenantContext::class)->runFor($tenant->id, function () use ($fiscalId) {
            DB::table('fiscal_documents')->where('id', $fiscalId)->update([
                'pdf_reference' => '[retention]',
                'updated_at' => now(),
            ]);
        });

        return 'ventvault/'.$id.'.pdf';
    });
    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    Storage::disk('local')->assertExists($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe('[retention]');
    });
});

it('S2: per-tenant zárat tart a feldolgozás alatt, utána elengedi', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-lock', new PdfResult('%PDF-1.4 L'));
        archive_fiscal_row($tenant->id, $documentId, $account, $reference);
    });

    $heldDuringStore = null;

    $fake = new ScriptedDocumentArchive(onStore: function (string $id) use ($tenant, &$heldDuringStore): string {
        $attempt = DB::connection('pgsql_owner')->selectOne(
            'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
            [FiscalArchiveLock::NAMESPACE, $tenant->id],
        );

        $heldDuringStore = ! $attempt->taken;

        if ($attempt->taken) {
            // Ne maradjon zár, ha véletlenül mégis sikerült — nem ezt méri a
            // teszt, csak a mellékhatását takarítja el.
            DB::connection('pgsql_owner')->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
                FiscalArchiveLock::NAMESPACE, $tenant->id,
            ]);
        }

        return 'ventvault/'.$id.'.pdf';
    });
    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($heldDuringStore)->toBeTrue();

    // Utána szabad.
    $after = DB::connection('pgsql_owner')->selectOne(
        'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
        [FiscalArchiveLock::NAMESPACE, $tenant->id],
    );

    expect($after->taken)->toBeTrue();

    DB::connection('pgsql_owner')->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
        FiscalArchiveLock::NAMESPACE, $tenant->id,
    ]);
});

it('S3: a fiskális megőrzési határon túli dokumentumot nem mozgatja', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    // Az alapértelmezés (fiscal_years=8, fiscal_margin_years=1) mellett a
    // határ jóval 2026 előtt van — egy 2010-es issued_at biztosan túl esik
    // rajta, `ventpay:prune-fiscal` ugyanezzel a sorral törölné.
    $oldReference = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-lejart', new PdfResult('%PDF-1.4 M'));
        $fiscalId = archive_fiscal_row($tenant->id, $documentId, $account, $reference);

        DB::table('fiscal_documents')->where('id', $fiscalId)->update(['issued_at' => '2010-01-01 10:00:00']);

        return $reference;
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($fake->storeCalls)->toBe(0);
    Storage::disk('local')->assertExists($oldReference);
});

it('S4: ha az olvasás-visszaellenőrzés eltér, nem veszélyezteti az egyetlen helyi másolatot', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $fake = new ScriptedDocumentArchive(onRetrieve: fn (): PdfResult => new PdfResult('%PDF-1.4 MÁS TARTALOM'));
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-hamis-visszaolvasas', new PdfResult('%PDF-1.4 EREDETI'));

        return [archive_fiscal_row($tenant->id, $documentId, $account, $reference), $reference];
    });

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    Storage::disk('local')->assertExists($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe($oldReference);
    });
});

it('S5: ha a feloldott archívum ugyanaz az implementáció, mint a pending, megtagadja — nem csak a config-nevet nézi', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    // Szándékosan a valódi PendingVaultArchive-ot kötjük DocumentArchive-ként
    // — ahogy egy hibás re-bind is tehetné, a driver NEVÉTŐL függetlenül.
    app()->instance(DocumentArchive::class, app(PendingVaultArchive::class));

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();
});

it('S5: ha az új hivatkozás megegyezik a régivel, nem törli — ugyanaz a fájl lenne', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $oldReference = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $reference = app(PendingVaultArchive::class)->store('fd-azonos', new PdfResult('%PDF-1.4 N'));
        archive_fiscal_row($tenant->id, $documentId, $account, $reference);

        return $reference;
    });

    $fake = new ScriptedDocumentArchive(onStore: fn (): string => $oldReference);
    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    // A fájl a régi helyén maradt — nem törölte, mert az új hivatkozás
    // ugyanaz volt, mint a régi.
    Storage::disk('local')->assertExists($oldReference);
});

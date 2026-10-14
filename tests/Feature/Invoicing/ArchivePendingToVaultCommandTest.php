<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\PendingVaultArchive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
 * @param  array<string, mixed>  $overrides
 * @return string the fiscal_document id
 */
function archive_fiscal_row(string $tenantId, string $documentId, string $accountId, ?string $pdfReference, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('fiscal_documents')->insert($overrides + [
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

/**
 * The real shape production writes: the fiscal document id decided FIRST,
 * then `PendingVaultArchive::store()` called with THAT id — exactly like
 * `DatabaseFiscalIssuance::archivePdf()` does — and only then the row
 * inserted pointing at the reference `store()` returned.
 *
 * `recoverOrphans()` reads a local FILENAME back as a fiscal document id
 * (SHOULD #4): a fixture that stored a file under an unrelated label, the
 * way earlier tests here did, would leave that label sitting in the
 * directory whenever a test's row is never fully moved — and a lookup by an
 * id that names no real row (or worse, is not even a valid uuid) is exactly
 * the shape a bug in that lookup would need to be caught by.
 *
 * @return array{0: string, 1: string} [$fiscalDocumentId, $pdfReference]
 */
function archive_pending_document(string $tenantId, string $documentId, string $accountId, string $bytes): array
{
    $id = (string) Str::uuid();
    $reference = app(PendingVaultArchive::class)->store($id, new PdfResult($bytes));

    archive_fiscal_row($tenantId, $documentId, $accountId, $reference, ['id' => $id]);

    return [$id, $reference];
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

    [, $reference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 A');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    Storage::disk('local')->assertExists($reference);

    $this->context->runFor($tenant->id, function () use ($reference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $reference)->exists())->toBeTrue();
    }, Mode::Test);
});

it('force nélkül (alapból) csak jelent, és semmit nem mozgat', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [, $reference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 B');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault')->assertSuccessful();

    expect($fake->storeCalls)->toBe(0);
    Storage::disk('local')->assertExists($reference);

    $this->context->runFor($tenant->id, function () use ($reference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $reference)->exists())->toBeTrue();
    }, Mode::Test);
});

it('--force ténylegesen átmozgatja a konfigurált archívumba, és a régi fájlt eltünteti', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 C');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($fake->storeCalls)->toBe(1)
        ->and($fake->stored[0]['bytes'])->toBe('%PDF-1.4 C');

    Storage::disk('local')->assertMissing($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        $row = DB::table('fiscal_documents')->where('id', $fiscalId)->first();

        expect($row->pdf_reference)->not->toBe($oldReference)
            ->and($row->pdf_reference)->not->toBeNull();
    }, Mode::Test);
});

it('idempotens: második futás nem mozgat újra semmit', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 D');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();
    expect($fake->storeCalls)->toBe(1);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();
    expect($fake->storeCalls)->toBe(1);
});

it('egy sikertelen mozgatás nem viszi el a helyi fájlt, és nem állítja meg a többi bérlőt', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    // A store() a FISKÁLIS SOR azonosítójával hívódik (a valódi
    // `DatabaseFiscalIssuance::archivePdf()`-fel egyezően) — a szkript ezért
    // a tartalom alapján dönt, amit a teszt már ismer.
    $fake = new ScriptedDocumentArchive(onStore: function (string $id, PdfResult $pdf): string {
        if ($pdf->bytes === '%PDF-1.4 E') {
            throw new RuntimeException('a cél archívum elutasította');
        }

        return 'ventvault/'.$id.'.pdf';
    });
    app()->instance(DocumentArchive::class, $fake);

    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    [, $badReference] = $this->context->runFor($alpha->id, function () use ($alpha) {
        $account = archive_account_for($alpha->id);
        $documentId = $this->createBillingDocument($alpha->id, 'HUF');

        return archive_pending_document($alpha->id, $documentId, $account, '%PDF-1.4 E');
    }, Mode::Test);

    [$goodFiscalId] = $this->context->runFor($beta->id, function () use ($beta) {
        $account = archive_account_for($beta->id);
        $documentId = $this->createBillingDocument($beta->id, 'HUF');

        return archive_pending_document($beta->id, $documentId, $account, '%PDF-1.4 F');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    // Alpha maradt, ahogy volt.
    Storage::disk('local')->assertExists($badReference);
    $this->context->runFor($alpha->id, function () use ($badReference) {
        expect(DB::table('fiscal_documents')->where('pdf_reference', $badReference)->exists())->toBeTrue();
    }, Mode::Test);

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

    [$alphaFiscalId] = $this->context->runFor($alpha->id, function () use ($alpha) {
        $account = archive_account_for($alpha->id);
        $documentId = $this->createBillingDocument($alpha->id, 'HUF');

        return archive_pending_document($alpha->id, $documentId, $account, '%PDF-1.4 G');
    }, Mode::Test);

    [$betaFiscalId] = $this->context->runFor($beta->id, function () use ($beta) {
        $account = archive_account_for($beta->id);
        $documentId = $this->createBillingDocument($beta->id, 'HUF');

        return archive_pending_document($beta->id, $documentId, $account, '%PDF-1.4 H');
    }, Mode::Test);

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

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 I');
    }, Mode::Test);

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
    }, Mode::Test);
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
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    expect($fake->storeCalls)->toBe(0);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $reference) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe($reference);
    }, Mode::Test);
});

it('BLOCKER: a discard() hibája után is sikeres a mozgatás — auditbejegyzés van, külön log üzenettel — és a recovery menet még ugyanabban a futásban eltünteti', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 J');
    }, Mode::Test);

    // A discard() a PENDING archívumon hasal el — a mögötte lévő diszket egy
    // olyan másolat helyettesíti, ami mindent átenged, csak a delete() ELSŐ
    // hívása bukik (a moveRows() saját próbálkozása); a MÁSODIK (a recovery
    // menet újrapróbálkozása) már sikerül — pontosan azt bizonyítva, hogy a
    // két menet független, és a helyi másolat MÉG EBBEN A FUTÁSBAN eltűnik,
    // ha a hiba nem tartós.
    $realDisk = Storage::disk('local');
    $flakyDisk = Mockery::mock(Filesystem::class);
    $flakyDisk->shouldReceive('exists')->andReturnUsing(fn (string $path): bool => $realDisk->exists($path));
    $flakyDisk->shouldReceive('get')->andReturnUsing(fn (string $path): ?string => $realDisk->get($path));
    $flakyDisk->shouldReceive('files')->andReturnUsing(fn (string $directory): array => $realDisk->files($directory));
    $flakyDisk->shouldReceive('delete')->andReturn(false, true);
    Storage::shouldReceive('disk')->with('local')->andReturn($flakyDisk);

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

        // SHOULD #2: a recovery menet saját audit sort ír, nem csak logot.
        expect(DB::table('audit_logs')
            ->where('resource_type', 'fiscal_document')
            ->where('resource_id', $fiscalId)
            ->where('action', 'fiscal_document.local_copy_discarded')
            ->exists())->toBeTrue();
    }, Mode::Test);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'could not remove the local copy'))
        ->once();

    Log::shouldHaveReceived('info')
        ->withArgs(fn (string $message): bool => str_contains($message, 'removed an orphaned local invoice PDF copy'))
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
    }, Mode::Test);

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
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault')
        ->assertSuccessful()
        ->expectsOutputToContain('1 orphaned local copy(ies) would be recovered.');

    Storage::disk('local')->assertExists($localPath);
});

it('SHOULD #1: NULL pdf_reference mellett a helyi fájlt jelenti, de nem törli', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    app()->instance(DocumentArchive::class, new ScriptedDocumentArchive);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    // Egy dokumentum, aminek a kiállítása a fájlt már letette, de a
    // `pdf_reference` oszlopot még nem írta vissza — vagy egy régi
    // konfiguráción futó worker épp most van a store() közepén. Egyik esetben
    // sem szabad úgy bánni vele, mint egy árvával.
    $localPath = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        $fiscalId = archive_fiscal_row($tenant->id, $documentId, $account, null);
        $localPath = 'ventvault-pending/'.$tenant->id.'/'.$fiscalId.'.pdf';
        Storage::disk('local')->put($localPath, '%PDF-1.4 folyamatban');

        return $localPath;
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('1 local copy(ies) with no archive reference yet — reported, not removed.');

    Storage::disk('local')->assertExists($localPath);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message): bool => str_contains($message, 'no archive reference yet'))
        ->once();
});

it('S2: CAS — ha a sort közben más módosítja, nem számít mozgatottnak és nem is sikertelen a MOVE; a recovery menet utólag rendbe teszi', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 K');
    }, Mode::Test);

    $fake = new ScriptedDocumentArchive(onStore: function (string $id) use ($tenant, $fiscalId): string {
        // Egy MÁSIK író — egy párhuzamos futás, vagy `ventpay:prune-fiscal`
        // — épp a store() és e parancs saját UPDATE-je közötti pillanatban
        // módosítja ugyanazt a sort.
        app(TenantContext::class)->runFor($tenant->id, function () use ($fiscalId) {
            DB::table('fiscal_documents')->where('id', $fiscalId)->update([
                'pdf_reference' => '[retention]',
                'updated_at' => now(),
            ]);
        }, Mode::Test);

        return 'ventvault/'.$id.'.pdf';
    });
    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    // A MOVE saját CAS-a nem írta felül a másik író döntését.
    $this->context->runFor($tenant->id, function () use ($fiscalId) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe('[retention]');
    }, Mode::Test);

    // A régi, immár gazdátlan helyi fájlt viszont — MÉG EBBEN A FUTÁSBAN — a
    // recovery menet megtalálta és eltávolította: a sor `[retention]`, tehát
    // nem "folyamatban lévő", hanem valódi árva.
    Storage::disk('local')->assertMissing($oldReference);
});

it('S2: per-tenant zárat tart a feldolgozás alatt, utána elengedi', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 L');
    }, Mode::Test);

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
    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');
        [$fiscalId, $reference] = archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 M');

        DB::table('fiscal_documents')->where('id', $fiscalId)->update(['issued_at' => '2010-01-01 10:00:00']);

        return [$fiscalId, $reference];
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    expect($fake->storeCalls)->toBe(0);
    Storage::disk('local')->assertExists($oldReference);
});

it('BLOCKER: a határ előtti eredeti számlát mozgatja, ha egy határon BELÜLI helyesbítő még rá hivatkozik', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');
    $fake = new ScriptedDocumentArchive;
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        // Az eredeti, a határ ELŐTT kiállítva.
        [$fiscalId, $reference] = archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 EREDETI');
        DB::table('fiscal_documents')->where('id', $fiscalId)->update(['issued_at' => '2010-01-01 10:00:00']);

        // Egy helyesbítő UGYANARRA a billing_documentre, a határon BELÜL —
        // ez az, ami miatt `ventpay:prune-fiscal` az EREDETIT sem törölné
        // (`FiscalRetentionEligibility`, a `whereNotExists` rész).
        archive_fiscal_row($tenant->id, $documentId, $account, null, [
            'kind' => 'storno', 'issued_at' => now(), 'number' => 'H-1', 'external_id' => 'XH-1',
        ]);

        return [$fiscalId, $reference];
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    // Az eredeti ÁTMENT — nem maradt ki csak azért, mert a SAJÁT issued_at-ja
    // a határ előtti.
    expect($fake->storeCalls)->toBe(1)
        ->and($fake->stored[0]['id'])->toBe($fiscalId);

    Storage::disk('local')->assertMissing($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->not->toBe($oldReference);
    }, Mode::Test);
});

it('S4: ha az olvasás-visszaellenőrzés eltér, nem veszélyezteti az egyetlen helyi másolatot', function () {
    config()->set('ventpay.invoicing.archive.driver', 'ventvault');

    $fake = new ScriptedDocumentArchive(onRetrieve: fn (): PdfResult => new PdfResult('%PDF-1.4 MÁS TARTALOM'));
    app()->instance(DocumentArchive::class, $fake);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    [$fiscalId, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 EREDETI');
    }, Mode::Test);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertFailed();

    Storage::disk('local')->assertExists($oldReference);

    $this->context->runFor($tenant->id, function () use ($fiscalId, $oldReference) {
        expect(DB::table('fiscal_documents')->where('id', $fiscalId)->value('pdf_reference'))->toBe($oldReference);
    }, Mode::Test);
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

    [, $oldReference] = $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = archive_account_for($tenant->id);
        $documentId = $this->createBillingDocument($tenant->id, 'HUF');

        return archive_pending_document($tenant->id, $documentId, $account, '%PDF-1.4 N');
    }, Mode::Test);

    $fake = new ScriptedDocumentArchive(onStore: fn (): string => $oldReference);
    app()->instance(DocumentArchive::class, $fake);

    $this->artisan('ventpay:archive-pending-to-vault', ['--force' => true])->assertSuccessful();

    // A fájl a régi helyén maradt — nem törölte, mert az új hivatkozás
    // ugyanaz volt, mint a régi.
    Storage::disk('local')->assertExists($oldReference);
});

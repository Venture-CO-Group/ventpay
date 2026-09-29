<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalHealth;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\MismatchedFiscalDocument;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalHealth;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * `ventpay:check-fiscal` — HUMAN-QUEUE #62 (a)(c).
 *
 * Two failures, one command: a fiscal document nobody has moved on (a), and
 * one whose invoicer-reported total disagrees with what ventPay asked for
 * (c). Both repeat every day until a person resolves the row — that is the
 * whole point of a SCHEDULED check over a one-time log line.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
});

function fiscal_account_for(string $tenantId): string
{
    $id = (string) Str::uuid();

    DB::table('invoicer_accounts')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'provider' => 'null',
        'active' => true, 'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/**
 * A `fiscal_documents` row, written directly — the states this command reads
 * are terminal or aged, and driving the real retry machinery to reach each of
 * them would make every test here a test of `DatabaseFiscalIssuance` as well.
 *
 * @param  array<string, mixed>  $overrides
 */
function fiscal_row(string $tenantId, string $documentId, string $accountId, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('fiscal_documents')->insert($overrides + [
        'id' => $id,
        'tenant_id' => $tenantId,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => $accountId,
        'kind' => 'invoice',
        'state' => 'pending',
        'idempotency_key' => 'k-'.Str::random(12),
        'attempts' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

it('egy ELUTASÍTOTT (failed) helyesbítő riaszt és nem nulla kóddal áll meg — és MÁSNAP is riaszt', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        // A helyesbítőnek hitelesnek kell lennie a bizonylatra: a séma
        // `fiscal_documents_correction_has_a_credit` kényszere ezt írja elő,
        // és a hozzá tartozó jóváírás sornak léteznie kell.
        $creditId = (string) Str::uuid();
        DB::table('billing_document_credits')->insert([
            'id' => $creditId, 'tenant_id' => $tenant->id, 'billing_document_id' => $documentId,
            'amount_minor' => 5_000, 'tax_minor' => 1_063, 'receivable_relief_minor' => 5_000,
            'refund_due_minor' => 0, 'currency' => 'HUF', 'reason' => 'teszt',
            'idempotency_key' => 'k-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        fiscal_row($tenant->id, $documentId, $account, [
            'kind' => 'correction',
            'billing_document_credit_id' => $creditId,
            'state' => 'failed',
            'last_error_code' => '54',
            'attempts' => 1,
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'stuck')
            && $context['credit_driven_ids'] !== [])
        ->once();

    // MÁSNAP — a sor még mindig `failed`, tehát a riasztás megismétlődik. Egy
    // egyszeri log az elhagyás pillanatában már létezik és nem volt elég: a
    // `Log::spy()` egyetlen mockon gyűjt a teszt egészében, tehát a MÁSODIK
    // futás után a hívás összesen KÉTSZER történt — ez maga a mérendő
    // állítás, nem egy második, nullázott spy.
    Carbon::setTestNow(Carbon::now()->addDay());

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'stuck')
            && $context['credit_driven_ids'] !== [])
        ->twice();

    Carbon::setTestNow();
});

it('egy ABANDONED számla is riaszt', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'abandoned',
            'attempts' => 8,
            'last_error_code' => 'request_not_buildable',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'stuck'))->once();
});

it('egy FRISS pending sor nem riaszt, egy RÉGI viszont igen', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);

        $freshDocumentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');
        fiscal_row($tenant->id, $freshDocumentId, $account, [
            'state' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    });

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    // UGYANAZ a fiók: az `invoicer_accounts_one_active` egy aktív fiókot
    // enged tenantonként, tehát egy második beszúrás itt ütközne — nem a
    // mérendő állítás, csak a fixtúra hibája volna.
    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = (string) DB::table('invoicer_accounts')->where('tenant_id', $tenant->id)->value('id');
        $oldDocumentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $oldDocumentId, $account, [
            'state' => 'pending',
            'created_at' => now()->subHours(25),
            'updated_at' => now()->subHours(25),
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'stuck'))->once();
});

it('egy TISZTA bérlő nulla kóddal zár, nyom nélkül', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'expected_net_minor' => 10_000,
            'expected_vat_minor' => 2_700,
            'reported_gross_minor' => 12_700,
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('egy bérlő HIBÁJA nem állítja meg a többit', function () {
    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    // Beta valóban stuck, Alpha dobjon — a valódi `DatabaseFiscalHealth`
    // helyett egy dubló, ami a KÖTÖTT bérlő szerint dönt, ugyanúgy, ahogy a
    // `ReconcileCommandTest` teszi a Reconciliation kontraktussal.
    $this->context->runFor($beta->id, function () use ($beta) {
        $account = fiscal_account_for($beta->id);
        $documentId = $this->createFinalizableDocument($beta->id, 12_700, 2_700, 'HUF');

        fiscal_row($beta->id, $documentId, $account, ['state' => 'abandoned', 'attempts' => 8]);
    });

    app()->instance(FiscalHealth::class, new class($alpha->id) implements FiscalHealth
    {
        public function __construct(private readonly string $failFor) {}

        public function stuck(int $pendingAfterHours): array
        {
            if (app(TenantContext::class)->id() === $this->failFor) {
                throw new RuntimeException('a lekérdezés elhasalt');
            }

            return app(DatabaseFiscalHealth::class)->stuck($pendingAfterHours);
        }

        public function mismatched(): array
        {
            return app(DatabaseFiscalHealth::class)->mismatched();
        }

        public function unreportedCount(): int
        {
            return app(DatabaseFiscalHealth::class)->unreportedCount();
        }
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'tenant check')
            || str_contains($message, 'tenant.'))
        ->atLeast()->once();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'stuck'))->once();
});

it('a bérlő-elszigetelés áll: B stuck sora NEM jelenik meg A alatt', function () {
    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($beta->id, function () use ($beta) {
        $account = fiscal_account_for($beta->id);
        $documentId = $this->createFinalizableDocument($beta->id, 12_700, 2_700, 'HUF');

        fiscal_row($beta->id, $documentId, $account, ['state' => 'abandoned', 'attempts' => 8]);
    });

    $this->artisan('ventpay:check-fiscal', ['--tenant' => $alpha->id])->assertSuccessful();
});

it('MISMATCH: eltérő jelentett bruttó riaszt, nem nulla kóddal', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'expected_net_minor' => 10_000,
            'expected_vat_minor' => 2_700,
            // A szolgáltató mást mond, mint amit kértünk.
            'reported_gross_minor' => 12_000,
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1
            && str_contains($context['documents'][0], 'expected_gross=12700')
            && str_contains($context['documents'][0], 'reported_gross=12000'))
        ->once();
});

it('MISMATCH: egyező bruttó mellett is riaszt, ha a NETTÓ egy fillérrel eltér', function () {
    // A valódi kockázat nem a bruttó — az arányosított ÁFA csúszhat egy
    // fillérrel úgy, hogy a bruttó véletlenül összeadódik. Ez a bontás, amit
    // egy csak-bruttó összevetés soha nem venne észre.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'expected_net_minor' => 10_000,
            'reported_gross_minor' => 12_700,
            // Egy fillérrel eltér — a bruttó közben egyezik.
            'reported_net_minor' => 9_999,
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1
            && str_contains($context['documents'][0], 'expected_gross=12700')
            && str_contains($context['documents'][0], 'reported_gross=12700')
            && str_contains($context['documents'][0], 'expected_net=10000')
            && str_contains($context['documents'][0], 'reported_net=9999'))
        ->once();
});

it('MISMATCH: a jelentett NETTÓ hiánya, egyező bruttó mellett, nem riaszt', function () {
    // A nettó hiánya azt jelenti, hogy nincs mit összevetni — nem azt, hogy
    // eltér. Ha ez riasztást váltana ki, minden olyan válasz, ami a bruttót
    // adja meg és a nettót nem (lásd `SzamlazzHuInvoicerTest`), hamis
    // riasztást okozna minden éjjel.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'expected_net_minor' => 10_000,
            'reported_gross_minor' => 12_700,
            // Nincs `reported_net_minor`.
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('MISMATCH: egyenlő jelentett bruttó rendben van', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'reported_gross_minor' => 12_700,
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('MISMATCH: a jelentett összeg ABSZOLÚT értékben mérve egyezik a helyesbítőn is', function () {
    // Egy helyesbítő a szolgáltatónál esetleg NEGATÍV előjellel jelenik meg —
    // ez az előjel-konvenció nincs ellenőrizve az élő szolgáltató ellen (lásd
    // a `SzamlazzHuInvoicer` docblockját), tehát az összevetés az ABSZOLÚT
    // értéket nézi.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        $creditId = (string) Str::uuid();
        DB::table('billing_document_credits')->insert([
            'id' => $creditId, 'tenant_id' => $tenant->id, 'billing_document_id' => $documentId,
            'amount_minor' => 5_000, 'tax_minor' => 1_063, 'receivable_relief_minor' => 5_000,
            'refund_due_minor' => 0, 'currency' => 'HUF', 'reason' => 'teszt',
            'idempotency_key' => 'k-1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        fiscal_row($tenant->id, $documentId, $account, [
            'kind' => 'correction',
            'billing_document_credit_id' => $creditId,
            'state' => 'issued',
            'external_id' => 'X-2',
            'number' => '2026-A-2',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 5_000,
            'reported_gross_minor' => -5_000,
            'amount_currency' => 'HUF',
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('UNREPORTED: elvárt összeg jelentett nélkül tájékoztató, nem hiba — nulla kóddal zár', function () {
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'amount_currency' => 'HUF',
            // Nincs `reported_gross_minor`.
        ]);
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('a mismatch dokumentum-objektum megnevezi a bizonylatot, a jóváírást és a fajtát', function () {
    $document = new MismatchedFiscalDocument(
        id: 'fd-1',
        billingDocumentId: 'bd-1',
        billingDocumentCreditId: 'credit-1',
        kind: FiscalDocumentKind::Correction,
        expectedGrossMinor: 5_000,
        reportedGrossMinor: 4_000,
        expectedNetMinor: 3_937,
        reportedNetMinor: 3_150,
        currency: 'HUF',
    );

    expect($document->id)->toBe('fd-1')
        ->and($document->billingDocumentCreditId)->toBe('credit-1')
        ->and($document->kind)->toBe(FiscalDocumentKind::Correction);
});

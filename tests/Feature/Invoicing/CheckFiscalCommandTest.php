<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\FiscalHealth;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalHealth;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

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

afterEach(fn () => Carbon::setTestNow());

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
    }, Mode::Test);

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
    }, Mode::Test);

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
    }, Mode::Test);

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
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')->withArgs(fn (string $message): bool => str_contains($message, 'stuck'))->once();
});

it('S6 (séma-szinten): egy RÉGI created_at-tal, de FRISS reopened_at-tal rendelkező pending sor nem riaszt azonnal', function () {
    // Gyors, elszigetelt mérés a `stuck()` kor-számításának SQL-jére —
    // közvetlenül a `reopened_at` oszlopot állítva, a `reopen()` metódus
    // meghívása nélkül. A VALÓDI útvonalat (`reopen()` → sikertelen kísérlet
    // → parancs) a következő teszt méri; ez itt azt bizonyítja, hogy maga a
    // `greatest(created_at, coalesce(reopened_at, created_at))` kifejezés
    // helyesen olvassa a friss `reopened_at`-et, akármi is írta oda.
    //
    // NEM `outcome_established_at` — az a mező semmit nem befolyásol itt
    // (lásd a `stuck()` saját kommentjét), és ha ezt a tesztet azzal írnánk,
    // zölden menne át anélkül, hogy bármit mérne.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'pending',
            'created_at' => now()->subDays(400),
            'updated_at' => now(),
            'reopened_at' => now(),
        ]);
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('S6 (VALÓS útvonal): reopen() UTÁN egy kimaradó kísérlet nem viszi vissza a sort azonnal stuck-ba', function () {
    // A `DatabaseFiscalIssuance::claim()` MINDEN kísérleten nullázza az
    // `outcome_established_at`-et — ez a régi (első kör) hibája: a
    // visszanyitás utáni ELSŐ sikertelen kísérlet már null-t hagyott volna
    // ott, és a következő 05:10-es futás azonnal újra stuck-nak látta volna a
    // sort. A `reopened_at` egy KÜLÖN oszlop, amit `claim()` és `release()`
    // sosem nyúl hozzá — csak a `reopen()` írja.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $fiscalId = null;

    $this->context->runFor($tenant->id, function () use ($tenant, &$fiscalId) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        // Régóta ABANDONED — de ALACSONY kísérletszámmal: a visszanyitás nem
        // nullázza a számlálót (a dokumentum saját szava szerint), tehát egy
        // magas kísérletszámú sor az ELSŐ visszanyitott próbálkozáson rögtön
        // újra kimerülne — az attól különböző, most mérendő eseményt fedné el.
        $fiscalId = fiscal_row($tenant->id, $documentId, $account, [
            'state' => 'abandoned',
            'attempts' => 1,
            'last_error_code' => 'request_not_buildable',
            'created_at' => now()->subDays(400),
            'updated_at' => now()->subDays(400),
        ]);

        // A visszanyitás utáni kísérlet a szolgáltatóhoz megy — és most
        // KIMARADÁST kap.
        app()->instance(Invoicer::class, new ScriptedInvoicer(
            onIssue: fn (): never => throw InvoicerUnavailable::because('a szolgáltató nem válaszolt'),
            onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
        ));
        app()->forgetInstance(FiscalIssuance::class);

        try {
            // Ez maga a mérendő esemény: a visszanyitás a queue-t SZINKRON
            // futtatja (nincs `Queue::fake()`), tehát az első kísérlet itt,
            // ebben a hívásban hasal el, és a kivétel idáig felbuborékol.
            app(FiscalIssuance::class)->reopen($fiscalId, 'ellenőrizve, nincs sztornó a szolgáltatónál', 'Kovács Anna');
        } catch (InvoicerUnavailable) {
            // Várt: a sor `pending` marad, a `reopened_at` a visszanyitás
            // pillanatát mutatja.
        }
    }, Mode::Test);

    // A LEKÉRDEZÉS is bérlőhöz kötve fut — az RLS a bérlő kötése nélkül
    // semmit nem ad vissza, a `runFor()` pedig visszaállítja a korábbi
    // (kötetlen) állapotot, amint a blokkja véget ért.
    $row = $this->context->runFor(
        $tenant->id,
        fn () => DB::table('fiscal_documents')->where('id', $fiscalId)->first(),
        Mode::Test,
    );

    expect($row->state)->toBe('pending')
        ->and((int) $row->attempts)->toBe(2)
        ->and($row->reopened_at)->not->toBeNull();

    // AZONNAL futtatva a parancs NEM riaszt — a visszanyitás friss.
    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');

    // `stuck_after_hours` múlva viszont igen — a visszanyitás sem örök mentesség.
    Carbon::setTestNow(Carbon::now()->addHours(25));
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
    }, Mode::Test);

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
    }, Mode::Test);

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

        public function noExpectedAmountsCount(): int
        {
            return app(DatabaseFiscalHealth::class)->noExpectedAmountsCount();
        }
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'tenant.')
            && $context['tenant_id'] === $alpha->id
            && $context['check'] === 'stuck')
        ->once();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'stuck and need a person'))
        ->once();
});

it('a bérlő-KÖTÉS hibája sem állítja meg a többit — más eset, mint egy ellenőrzés hibája', function () {
    // A `$context->runFor()` HÍVÁSA maga is dobhat — ez a NÉGY belső
    // `try`/`catch`-en (stuck/mismatched/unreported/no_expected_amounts) KÍVÜL
    // esik, mert egyik sem futott le: a bérlő kötése sosem sikerült. Enélkül
    // egy egyetlen bérlő kötési hibája megállítaná a TELJES ciklust, és minden
    // utána következő bérlő ellenőrizetlen maradna az éjszakára — pontosan az
    // a hiba, amit a négy belső blokk egy szinttel lejjebb megelőz.
    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($beta->id, function () use ($beta) {
        $account = fiscal_account_for($beta->id);
        $documentId = $this->createFinalizableDocument($beta->id, 12_700, 2_700, 'HUF');

        fiscal_row($beta->id, $documentId, $account, ['state' => 'abandoned', 'attempts' => 8]);
    }, Mode::Test);

    $real = app(TenantContext::class);

    app()->instance(TenantContext::class, new class($real, $alpha->id) implements TenantContext
    {
        public function __construct(private readonly TenantContext $real, private readonly string $failFor) {}

        public function has(): bool
        {
            return $this->real->has();
        }

        public function id(): string
        {
            return $this->real->id();
        }

        public function mode(): Mode
        {
            return $this->real->mode();
        }

        public function bind(string $tenantId, Mode $mode): void
        {
            $this->real->bind($tenantId, $mode);
        }

        public function forget(): void
        {
            $this->real->forget();
        }

        public function runFor(string $tenantId, Closure $callback, Mode $mode): mixed
        {
            if ($tenantId === $this->failFor) {
                throw new RuntimeException('a bérlő kötése elhasalt');
            }

            return $this->real->runFor($tenantId, $callback, $mode);
        }
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    // A `check` neve `bind` — nem `stuck`, `mismatched` és társai, mert egyik
    // sem futott le ezen a bérlőn.
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'tenant.')
            && $context['tenant_id'] === $alpha->id
            && $context['check'] === 'bind')
        ->once();

    // Beta VALÓBAN stuck, és ez a napló eléri — a kötési hiba Alfánál nem
    // állította meg a ciklust.
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message): bool => str_contains($message, 'stuck and need a person'))
        ->once();
});

it('S3: EGY ellenőrzés hibája ugyanazon a bérlőn nem rejti el a MÁSIK találatait', function () {
    // A `stuck()` dobjon EBBEN a tenantban — de a `mismatched()` ugyanarra a
    // tenantra ettől még lefusson, és a talált eltérés bekerüljön a napló
    // aggregált sorába. Egy közös `try` a háromra ezt a sort örökre elrejtette
    // volna, amíg valaki ki nem javítja a `stuck()`-ot.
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
            'reported_gross_minor' => 12_000,
            'amount_currency' => 'HUF',
        ]);
    }, Mode::Test);

    app()->instance(FiscalHealth::class, new class implements FiscalHealth
    {
        public function stuck(int $pendingAfterHours): array
        {
            throw new RuntimeException('a lekérdezés elhasalt');
        }

        public function mismatched(): array
        {
            return app(DatabaseFiscalHealth::class)->mismatched();
        }

        public function unreportedCount(): int
        {
            return app(DatabaseFiscalHealth::class)->unreportedCount();
        }

        public function noExpectedAmountsCount(): int
        {
            return app(DatabaseFiscalHealth::class)->noExpectedAmountsCount();
        }
    });

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'tenant.')
            && $context['check'] === 'stuck')
        ->once();

    // A MISMATCH aggregátum ELÉRTE a naplót, a `stuck()` hasalása ellenére.
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1
            && str_contains($context['documents'][0], 'expected_gross=12700'))
        ->once();
});

it('a bérlő-elszigetelés áll: B stuck és B mismatch sora sem jelenik meg A alatt — RLS, nem a --tenant szűrő', function () {
    // A `--tenant` opció csak azt méri, hogy a HÍVÓ ciklus kihagyja a másik
    // bérlőt — azt sosem kérdezi meg, hogy egy A-ra kötött kapcsolat egyáltalán
    // LÁTHATNÁ-e B sorait. Ez a teszt a valódi kontraktust hívja, A-ra kötve,
    // `--tenant` nélkül, és B mindkét fajta sorát elhelyezi.
    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($beta->id, function () use ($beta) {
        $account = fiscal_account_for($beta->id);

        $stuckDocumentId = $this->createFinalizableDocument($beta->id, 12_700, 2_700, 'HUF');
        fiscal_row($beta->id, $stuckDocumentId, $account, ['state' => 'abandoned', 'attempts' => 8]);

        $mismatchDocumentId = $this->createFinalizableDocument($beta->id, 12_700, 2_700, 'HUF');
        fiscal_row($beta->id, $mismatchDocumentId, $account, [
            'state' => 'issued',
            'external_id' => 'X-B',
            'number' => '2026-B-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'reported_gross_minor' => 12_000,
            'amount_currency' => 'HUF',
        ]);
    }, Mode::Test);

    $this->context->runFor($alpha->id, function () {
        $health = app(FiscalHealth::class);

        expect($health->stuck(24))->toBe([])
            ->and($health->mismatched())->toBe([]);
    }, Mode::Test);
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
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1
            && str_contains($context['documents'][0], 'expected_gross=12700')
            && str_contains($context['documents'][0], 'reported_gross=12000'))
        ->once();
});

it('B2: egy SZÁMLA negatív jelentett bruttóval riaszt — nem abszolút értékben mérve', function () {
    // Csak a HELYESBÍTŐ előjele bizonytalan a szolgáltatónál (HUMAN-QUEUE
    // #51). Egy számla nem korrekció — negatív jelentett bruttó nem
    // előjel-konvenció kérdése, hanem valódi eltérés, és abszolút értékben
    // mérve ez a teszt zölden bukna meg: |−12700| = |12700|.
    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);

    $this->context->runFor($tenant->id, function () use ($tenant) {
        $account = fiscal_account_for($tenant->id);
        $documentId = $this->createFinalizableDocument($tenant->id, 12_700, 2_700, 'HUF');

        fiscal_row($tenant->id, $documentId, $account, [
            'kind' => 'invoice',
            'state' => 'issued',
            'external_id' => 'X-1',
            'number' => '2026-A-1',
            'is_fiscal' => true,
            'issued_at' => now(),
            'expected_gross_minor' => 12_700,
            'reported_gross_minor' => -12_700,
            'amount_currency' => 'HUF',
        ]);
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1)
        ->once();
});

it('B1: egy OLVASHATATLAN jelentett összeg is riaszt — nem "nincs mit összevetni"', function () {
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
            // Sem `reported_gross_minor`, sem `reported_net_minor` — csak a
            // jelző, ahogy egy olvashatatlan válasz után a sor állna.
            'reported_unreadable' => true,
        ]);
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertFailed();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => str_contains($message, 'disagree')
            && count($context['documents']) === 1
            && str_contains($context['documents'][0], 'reported_unreadable=true'))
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
    }, Mode::Test);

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
    }, Mode::Test);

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
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('MISMATCH: a jelentett összeg ABSZOLÚT értékben mérve egyezik a helyesbítőn is', function () {
    // Egy helyesbítő a szolgáltatónál esetleg NEGATÍV előjellel jelenik meg —
    // ez az előjel-konvenció nincs ellenőrizve az élő szolgáltató ellen (lásd
    // a `SzamlazzHuInvoicer` docblockját), tehát az összevetés az ABSZOLÚT
    // értéket nézi — de KIZÁRÓLAG a helyesbítőn: lásd a fenti B2 tesztet a
    // számlára.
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
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');
});

it('UNREPORTED: elvárt összeg jelentett nélkül tájékoztató, nem hiba — nulla kóddal zár, de naplóz', function () {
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
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');

    // S5: az információ NAPLÓBA is megy — nem csak a konzol kimenetébe, ami
    // egy ütemezett futásból nyomtalanul eltűnik.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['tenant_id'] === $tenant->id
            && $context['unreported'] === 1
            && $context['no_expected_amounts'] === 0)
        ->once();
});

it('S4/S5: az ELVÁRT ÖSSZEG NÉLKÜLI (a migráció előtti) kiállított sor külön, tájékoztató számban jelenik meg', function () {
    // A migráció előtt kiállított sorokon nincs elvárt összeg, és nem is lesz
    // — visszamenőleges kitöltés nélkül. Ezek a sorok a `mismatched()` és az
    // `unreportedCount()` számára is LÁTHATATLANOK; ha nincs saját számuk,
    // egy ilyen bérlő azt hinné, minden kiállított dokumentuma ellenőrizve
    // van, holott egyik sem az.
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
            // Nincs `expected_gross_minor` — a migráció előtti sor.
        ]);
    }, Mode::Test);

    Log::spy();

    $this->artisan('ventpay:check-fiscal')->assertSuccessful();

    Log::shouldNotHaveReceived('error');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $context['tenant_id'] === $tenant->id
            && $context['unreported'] === 0
            && $context['no_expected_amounts'] === 1)
        ->once();
});

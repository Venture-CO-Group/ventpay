<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 13. A fiskális kiállítás önálló életciklus: a szolgáltató adja a
 * sorszámot, ventPay tárolja. Ami itt a tétje, az nem egy mező, hanem két
 * tiltás — fiskális sorszámot nem generálunk, és a kiállítás nem blokkolja a
 * fizetést.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

function invoicer_account(array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::transaction(fn () => DB::table('invoicer_accounts')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'provider' => 'szamlazz',
        'active' => true,
        'display_name' => 'Teszt fiók',
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    return $id;
}

/**
 * Mentőpontban: a Postgresben egy elbukott utasítás megmérgezi a tranzakciót,
 * tehát a teszten belüli MÁSODIK próba 25P02-vel hasalna el — és akkor nem a
 * saját kényszerét mérné, hanem az elsőét.
 */
function fiscal_document(string $documentId, array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::transaction(fn () => DB::table('fiscal_documents')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'billing_document_id' => $documentId,
        'invoicer_account_id' => test()->accountId,
        'kind' => 'invoice',
        'state' => 'pending',
        'idempotency_key' => 'inv-'.Str::random(10),
        'created_at' => now(),
        'updated_at' => now(),
    ]));

    return $id;
}

it('tenantonként PONTOSAN EGY aktív invoicer lehet', function () {
    // Spec 13.1: részleges unique index. Kettő aktív fiók azt jelentené, hogy
    // egy számla kiállítása attól függ, melyiket olvassa fel a lekérdezés —
    // és a sorszámtartomány a szolgáltatónál külön él fiókonként.
    invoicer_account();

    expect(fn () => invoicer_account(['provider' => 'masik']))
        ->toThrow(QueryException::class, 'invoicer_accounts_one_active');
});

it('inaktív fiókból viszont lehet több — a váltás nyoma', function () {
    invoicer_account(['active' => false]);
    invoicer_account(['active' => false, 'provider' => 'regi']);
    invoicer_account();

    expect(DB::table('invoicer_accounts')->count())->toBe(3);
});

it('egy bizonylatra egy fiskális kiállítás áll — a sztornó és a helyesbítő külön sor', function () {
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    fiscal_document($documentId);

    // Ugyanaz a fajta másodszor: az már két számla ugyanarra a teljesítésre.
    expect(fn () => fiscal_document($documentId))
        ->toThrow(QueryException::class, 'fiscal_documents_one_per_kind');

    // Sztornó ugyanarra a bizonylatra viszont rendben — más életszakasz.
    expect(fiscal_document($documentId, ['kind' => 'storno']))->not->toBeEmpty();
});

it('a kiállított dokumentum sorszám és külső azonosító NÉLKÜL nem lehet issued', function () {
    // A hatodik tiltás adatbázis-oldali fele: ventPay nem generál sorszámot,
    // tehát „kiállítva" állapot csak úgy létezhet, hogy a szolgáltató adott
    // egyet. Enélkül a sor azt állítaná, hogy van számla — és nincs.
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => fiscal_document($documentId, ['state' => 'issued']))
        ->toThrow(QueryException::class, 'fiscal_documents_issued_has_number');
});

it('a MEGHIÚSULT kiállítás nem hordozhat sorszámot', function () {
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => fiscal_document($documentId, [
        'state' => 'failed',
        'external_id' => 'SZ-1',
        'number' => '2026-1',
    ]))->toThrow(QueryException::class, 'fiscal_documents_failed_has_no_number');
});

it('MINDEN kísérlet sort hagy, a payload HASH-ével — nem a payloaddal', function () {
    // A payload vevőnevet, címet és összegeket tartalmaz. A vitában az a
    // kérdés, hogy UGYANAZT küldtük-e újra — arra a hash válaszol, és nem
    // tartja meg a személyes adatot nyolc évig.
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $fiscalId = fiscal_document($documentId);

    DB::table('fiscal_document_attempts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $fiscalId,
        'attempt' => 1,
        'payload_digest' => hash('sha256', 'payload'),
        'outcome' => 'failed',
        'error_code' => 'SZLA-3',
        'attempted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(DB::table('fiscal_document_attempts')->count())->toBe(1);

    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'fiscal_document_attempts')
        ->pluck('column_name')
        ->all();

    expect($columns)->not->toContain('payload')
        ->and($columns)->not->toContain('request_body')
        ->and($columns)->toContain('payload_digest');
});

it('a kísérlet-sort nem lehet módosítani vagy törölni', function () {
    // Ez az, ami egy adóhatósági vitában megvédhető — ha átírható, nem az.
    $this->accountId = invoicer_account();
    $fiscalId = fiscal_document($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    DB::table('fiscal_document_attempts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $fiscalId,
        'attempt' => 1,
        'payload_digest' => hash('sha256', 'x'),
        'outcome' => 'failed',
        'attempted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(fn () => DB::transaction(fn () => DB::update('update fiscal_document_attempts set outcome = ?', ['issued'])))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::delete('delete from fiscal_document_attempts')))
        ->toThrow(QueryException::class);
});

it('ugyanaz a kísérletszám kétszer nem létezhet egy dokumentumon', function () {
    $this->accountId = invoicer_account();
    $fiscalId = fiscal_document($this->createBillingDocument($this->tenant->id, withTaxDetermination: true));

    $attempt = [
        'tenant_id' => $this->tenant->id,
        'fiscal_document_id' => $fiscalId,
        'attempt' => 1,
        'payload_digest' => hash('sha256', 'x'),
        'outcome' => 'failed',
        'attempted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ];

    DB::table('fiscal_document_attempts')->insert(['id' => (string) Str::uuid()] + $attempt);

    expect(fn () => DB::table('fiscal_document_attempts')->insert(['id' => (string) Str::uuid()] + $attempt))
        ->toThrow(QueryException::class, 'fiscal_document_attempts_one_per_number');
});

it('a fiskális dokumentum a BIZONYLATHOZ és a FIÓKHOZ is horgonyzott, bérlőn belül', function () {
    $this->accountId = invoicer_account();

    expect(fn () => fiscal_document((string) Str::uuid()))
        ->toThrow(QueryException::class, 'fiscal_documents_document_same_tenant');

    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => fiscal_document($documentId, ['invoicer_account_id' => (string) Str::uuid()]))
        ->toThrow(QueryException::class, 'fiscal_documents_account_same_tenant');
});

it('az idempotencia-kulcs kötelező és egyedi a bérlőn belül', function () {
    // Spec 13.2: a kiállítás elé retry-hurok kerül. Kulcs nélkül egy
    // megismételt job MÁSODIK VALÓDI SZÁMLÁT kér a szolgáltatótól.
    $this->accountId = invoicer_account();
    $first = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $second = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    fiscal_document($first, ['idempotency_key' => 'ugyanaz']);

    expect(fn () => fiscal_document($second, ['idempotency_key' => 'ugyanaz']))
        ->toThrow(QueryException::class, 'fiscal_documents_idempotency');
});

it('az ELVÁRT bruttó a nettó és az áfa összege, ha egyáltalán van', function () {
    // HUMAN-QUEUE #62 (c) felülvizsgálati kör: a séma maga is megköveteli,
    // amit `recordExpectedAmounts()` amúgy is garantál — egy `FiscalAmounts`
    // sosem épül fel úgy, hogy a három szám ne adjon ki egymást.
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => fiscal_document($documentId, [
        'expected_net_minor' => 10_000,
        'expected_vat_minor' => 2_700,
        'expected_gross_minor' => 12_701,
        'amount_currency' => 'HUF',
    ]))->toThrow(QueryException::class, 'fiscal_documents_expected_amounts_add_up');
});

it('a devizakód HÁROM NAGYBETŰ, ha egyáltalán van', function () {
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);

    expect(fn () => fiscal_document($documentId, [
        'expected_net_minor' => 10_000,
        'expected_vat_minor' => 2_700,
        'expected_gross_minor' => 12_700,
        'amount_currency' => 'huf',
    ]))->toThrow(QueryException::class, 'fiscal_documents_amount_currency_shape');
});

it('az ELVÁRT összeg FAGYOTT, amint egyszer megvan — de UGYANAZZAL a számmal újraírható', function () {
    // A `DatabaseFiscalIssuance::recordExpectedAmounts()` idempotens
    // ismétlése ezt kell hogy tehesse — ugyanaz a szám, a claim előtt, minden
    // kísérleten. Ez a teszt a SÉMA saját garanciáját méri, nem az
    // alkalmazáskódét.
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $fiscalId = fiscal_document($documentId, [
        'expected_net_minor' => 10_000,
        'expected_vat_minor' => 2_700,
        'expected_gross_minor' => 12_700,
        'amount_currency' => 'HUF',
    ]);

    // UGYANAZ a szám — az azonos újraírás megengedett.
    expect(fn () => DB::table('fiscal_documents')->where('id', $fiscalId)->update([
        'expected_net_minor' => 10_000,
        'expected_vat_minor' => 2_700,
        'expected_gross_minor' => 12_700,
        'amount_currency' => 'HUF',
    ]))->not->toThrow(QueryException::class);

    // MÁS szám — visszautasítva. Belsőleg is összeadó, hogy egyértelműen a
    // FAGYASZTÁS kényszere fogja meg, ne az összeadási CHECK. Mentőpontban:
    // Postgresben egy elbukott utasítás megmérgezi a tranzakciót, tehát a
    // MÁSODIK próba enélkül 25P02-vel hasalna el — és akkor nem a saját
    // kényszerét mérné, hanem az elsőét.
    expect(fn () => DB::transaction(fn () => DB::table('fiscal_documents')->where('id', $fiscalId)->update([
        'expected_net_minor' => 9_000,
        'expected_vat_minor' => 2_700,
        'expected_gross_minor' => 11_700,
    ])))->toThrow(QueryException::class, 'already has an expected amount');

    // A DEVIZA egyedül is fagyott.
    expect(fn () => DB::transaction(fn () => DB::table('fiscal_documents')->where('id', $fiscalId)->update([
        'amount_currency' => 'EUR',
    ])))->toThrow(QueryException::class, 'already has an expected amount');
});

it('a ÚJRANYITÁS dátuma nem előzheti meg a dokumentum LÉTREJÖTTÉT', function () {
    // HUMAN-QUEUE #96 (g), a #88 review NIT-je: olcsó CHECK, mert a
    // `reopened_at`-et kizárólag a `reopen()` írja, és soha nem íródhat a
    // sor saját `created_at`-jánál korábbra — egy elgépelt vagy visszaadott
    // időbélyeg így az adatbázison akad el, nem csak az alkalmazáskódon.
    $this->accountId = invoicer_account();
    $documentId = $this->createBillingDocument($this->tenant->id, withTaxDetermination: true);
    $createdAt = now();

    expect(fn () => fiscal_document($documentId, [
        'created_at' => $createdAt,
        'reopened_at' => $createdAt->clone()->subMinute(),
    ]))->toThrow(QueryException::class, 'fiscal_documents_reopened_after_created');

    // Ugyanabban a pillanatban, illetve utána: mindkettő megengedett.
    expect(fiscal_document($documentId, [
        'created_at' => $createdAt,
        'reopened_at' => $createdAt,
    ]))->not->toBeEmpty();

    expect(fiscal_document($documentId, [
        'created_at' => $createdAt,
        'reopened_at' => $createdAt->clone()->addMinute(),
        'kind' => 'storno',
    ]))->not->toBeEmpty();
});

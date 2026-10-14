<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * Two ways to break an append-only journal that a single transaction never
 * shows, and that the grants alone do not close. These tests commit, because
 * both of them are about what a *later* transaction can do.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);
    $this->owner = DB::connection('pgsql_owner');
    $this->huf = new Currency('HUF', 0);

    $this->tenant = Tenant::create([
        'slug' => 'append-'.Str::random(6), 'name' => 'Append Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id, Mode::Test);

    $this->entry = $this->ledger->post(new JournalEntryDraft(
        description: 'eredeti',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', Money::of(1_000, $this->huf), Money::of(1_000, $this->huf)),
            JournalLineDraft::credit('4100', Money::of(1_000, $this->huf), Money::of(1_000, $this->huf)),
        ],
    ));
});

afterEach(function () {
    $this->clearCommittedData();
});

it('egy már commitolt tételhez nem lehet sort fűzni', function () {
    // A kiegyenlítettségi trigger a tétel beszúrásakor fut. Egy későbbi
    // tranzakcióból beszúrt sor minden más kényszeren átmenne — azonos deviza,
    // egy oldal, nem negatív, szabad line_number —, és a tételt véglegesen
    // kiegyenlítetlenné tenné: kivenni már nem lehetne, az ellentételezés
    // pedig a hamis sort is átvinné.
    expect(fn () => DB::table('journal_lines')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'journal_entry_id' => $this->entry->id,
        'line_number' => 99,
        'account_code' => '1100',
        'debit_minor' => 500_000,
        'credit_minor' => 0,
        'currency' => 'HUF',
        'huf_amount_minor' => 500_000,
        'created_at' => now(),
    ]))->toThrow(QueryException::class);

    expect(DB::table('journal_lines')->where('journal_entry_id', $this->entry->id)->count())->toBe(2);
});

it('kiegyenlített sorpárral sem lehet utólag bővíteni a tételt', function () {
    // Nem csak az egyenleg védendő: egy commitolt tétel tartalma az, ami a
    // bizonylaton szerepel. Kiegészíteni utólag nem javítás, hanem átírás —
    // ezért mondja ki a fejléc a sorok számát és az összeget, és ezért nem
    // lehet egyiket sem utólag hozzáigazítani (nincs UPDATE jog).
    expect(fn () => DB::transaction(function (): void {
        foreach ([['1100', 100, 0], ['4100', 0, 100]] as $index => [$account, $debit, $credit]) {
            DB::table('journal_lines')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenant->id,
                'journal_entry_id' => $this->entry->id,
                'line_number' => 50 + $index,
                'account_code' => $account,
                'debit_minor' => $debit,
                'credit_minor' => $credit,
                'currency' => 'HUF',
                'huf_amount_minor' => 100,
                'created_at' => now(),
            ]);
        }
        // PDOException, nem QueryException: a halasztott ellenőrzés a commitkor
        // sül el, azt pedig a Laravel nem burkolja be. A lényeg, hogy a
        // tranzakció nem tud lezárulni.
    }))->toThrow(PDOException::class);

    expect(DB::table('journal_lines')->where('journal_entry_id', $this->entry->id)->count())->toBe(2);
});

it('a törlést a trigger fogja, nem csak a hiányzó grant', function () {
    // Az append-only ma azon áll, hogy az app role-nak nincs DELETE joga. Ez
    // egy jövőbeli grant-tól van egy lépésre — és a kaszkádoló FK amúgy is a
    // jogosultság-ellenőrzés megkerülésével fut. Itt megadjuk azt a jogot,
    // amitől félünk, és megnézzük, hogy a szerkezet önmagában is tart-e.
    $role = (string) config('ventpay.tenancy.app_role');

    $this->owner->statement("grant delete on journal_lines to {$role}");

    try {
        expect(fn () => DB::delete('delete from journal_lines'))->toThrow(QueryException::class);

        expect(DB::table('journal_lines')->count())->toBe(2);
    } finally {
        $this->owner->statement("revoke delete on journal_lines from {$role}");
    }
});

it('a tenant kaszkádoló törlése sem viszi el a tételt az app role alól', function () {
    $role = (string) config('ventpay.tenancy.app_role');

    // A veszélyes út: a Postgres a referenciális integritást az RLS és a
    // jogosultság-ellenőrzés megkerülésével futtatja, tehát a tenant törlése
    // olyan sorokat vinne, amikhez a role-nak semmilyen joga nincs.
    $this->owner->statement("grant delete on tenants to {$role}");

    try {
        expect(fn () => DB::table('tenants')->where('id', $this->tenant->id)->delete())
            ->toThrow(QueryException::class);

        expect($this->owner->table('journal_lines')->count())->toBe(2);
    } finally {
        $this->owner->statement("revoke delete on tenants from {$role}");
    }
});

it('a tulajdonos továbbra is takaríthat — a megőrzés utáni törlés tudatos aktus', function () {
    // Ha a trigger a tulajdonost is fogná, egy tenant adatainak törlése
    // lehetetlenné válna, és az append-only adatmegőrzési csapdává alakulna.
    // Az M6.6c óta ki kell mondani: a számviteli nyilvántartású bérlőt csak
    // egy megőrzés-utáni purge-ot bejelentő munkamenet törölheti.
    $this->owner->statement("select set_config('ventpay.retention_purge', 'on', false)");
    $this->owner->table('tenants')->where('id', $this->tenant->id)->delete();
    $this->owner->statement("select set_config('ventpay.retention_purge', '', false)");

    expect($this->owner->table('journal_lines')->count())->toBe(0);
});

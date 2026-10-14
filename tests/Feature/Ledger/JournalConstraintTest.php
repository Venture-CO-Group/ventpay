<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

/**
 * Raw inserts on purpose: these tests are about what the database refuses, not
 * about what the application declines to ask for. A balance rule enforced in
 * PHP is a balance rule with a way around it.
 *
 * @param  list<array{account: string, debit?: int, credit?: int}>  $lines
 */
function post_raw_entry(
    array $lines,
    string $currency = 'HUF',
    ?string $reverses = null,
    ?int $declaredLines = null,
    ?int $declaredTotal = null,
): string {
    $entryId = (string) Str::uuid();
    $total = array_sum(array_map(fn (array $line): int => $line['debit'] ?? 0, $lines));

    DB::transaction(function () use ($entryId, $lines, $currency, $reverses, $declaredLines, $declaredTotal, $total): void {
        DB::table('journal_entries')->insert([
            'id' => $entryId,
            'tenant_id' => DB::table('tenants')->value('id'),
            'occurred_at' => now(),
            'description' => 'probe',
            'currency' => $currency,
            'line_count' => $declaredLines ?? max(count($lines), 2),
            'total_minor' => $declaredTotal ?? max($total, 1),
            'reverses_entry_id' => $reverses,
            'created_by' => 'system',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ($lines as $index => $line) {
            DB::table('journal_lines')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => DB::table('tenants')->value('id'),
                'journal_entry_id' => $entryId,
                'line_number' => $index + 1,
                'account_code' => $line['account'],
                'debit_minor' => $line['debit'] ?? 0,
                'credit_minor' => $line['credit'] ?? 0,
                'currency' => $currency,
                'huf_amount_minor' => ($line['debit'] ?? 0) + ($line['credit'] ?? 0),
                'created_at' => now(),
            ]);
        }

        // The constraint is DEFERRABLE INITIALLY DEFERRED, so it fires at
        // commit — and inside a test the outer transaction never commits.
        // Forcing it here is what makes these assertions about the database
        // rather than about the test harness.
        DB::statement('set constraints all immediate');
        // Back to deferred: IMMEDIATE lasts for the rest of the transaction,
        // and the next entry's header would then be checked before its lines.
        DB::statement('set constraints all deferred');
    });

    return $entryId;
}

it('a kiegyenlített tétel átmegy', function () {
    // A spec 14.3 első példája: nettó 100 EUR + 27% ÁFA.
    $entry = post_raw_entry([
        ['account' => '1200', 'debit' => 12_700],
        ['account' => '4100', 'credit' => 10_000],
        ['account' => '2100', 'credit' => 2_700],
    ], 'EUR');

    expect(DB::table('journal_lines')->where('journal_entry_id', $entry)->count())->toBe(3);
});

it('a kiegyenlítetlen tételt a DB fogja, nem a PHP', function () {
    // Ez a különbség lényege: ha csak alkalmazáslogika őrizné, egy nyers
    // insert, egy adatmigráció vagy egy konzolszkript megkerülné.
    expect(fn () => post_raw_entry([
        ['account' => '1200', 'debit' => 12_700],
        ['account' => '4100', 'credit' => 10_000],
    ], 'EUR'))->toThrow(QueryException::class);

    expect(DB::table('journal_entries')->count())->toBe(0)
        ->and(DB::table('journal_lines')->count())->toBe(0);
});

it('a tétel nem állíthat mást, mint amit a sorai tartalmaznak', function () {
    // A fejléc kimondja, hány sorból és mekkora összegből áll. Ha a sorok
    // ettől eltérnek, az nem javítás, hanem átírás — akkor is, ha az eltérő
    // sorok egymás közt kiegyenlítettek.
    expect(fn () => post_raw_entry([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ], declaredTotal: 999))->toThrow(QueryException::class);

    expect(fn () => post_raw_entry([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ], declaredLines: 4))->toThrow(QueryException::class);
});

it('a sor nélküli tételt is elutasítja', function () {
    // Egy tétel sorok nélkül nem kiegyenlített, hanem üres — és az üres tétel
    // egy elfelejtett leképzés nyoma.
    expect(fn () => post_raw_entry([]))->toThrow(QueryException::class);
});

it('egyetlen sorral nem egyenlíthető ki a tétel', function () {
    expect(fn () => post_raw_entry([['account' => '1200', 'debit' => 100]]))
        ->toThrow(QueryException::class);
});

it('egy soron nem lehet tartozik és követel is', function () {
    expect(fn () => post_raw_entry([
        ['account' => '1200', 'debit' => 100, 'credit' => 100],
        ['account' => '4100', 'credit' => 100, 'debit' => 100],
    ]))->toThrow(QueryException::class);
});

it('negatív összeget nem fogad el — az irányt a tartozik/követel adja', function () {
    expect(fn () => post_raw_entry([
        ['account' => '1200', 'debit' => -100],
        ['account' => '4100', 'credit' => -100],
    ]))->toThrow(QueryException::class);
});

it('a tétel minden sora ugyanabban a devizában van', function () {
    $entryId = (string) Str::uuid();

    expect(fn () => DB::transaction(function () use ($entryId): void {
        DB::table('journal_entries')->insert([
            'id' => $entryId,
            'tenant_id' => $this->tenant->id,
            'occurred_at' => now(),
            'description' => 'kevert deviza',
            'currency' => 'EUR',
            'created_by' => 'system',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        foreach ([['EUR', 12_700, 0], ['HUF', 0, 12_700]] as $index => [$currency, $debit, $credit]) {
            DB::table('journal_lines')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenant->id,
                'journal_entry_id' => $entryId,
                'line_number' => $index + 1,
                'account_code' => '1200',
                'debit_minor' => $debit,
                'credit_minor' => $credit,
                'currency' => $currency,
                'huf_amount_minor' => 12_700,
                'created_at' => now(),
            ]);
        }
    }))->toThrow(QueryException::class);
});

it('a HUF ellenérték kötelező minden soron', function () {
    // Devizás tételnél is forintban kell látni: enélkül a magyar könyvelés nem
    // tud vele mit kezdeni, és a ledger nem összegezhető.
    $columns = DB::selectOne(
        "select is_nullable from information_schema.columns
         where table_schema = 'public' and table_name = 'journal_lines'
           and column_name = 'huf_amount_minor'"
    );

    expect($columns?->is_nullable)->toBe('NO');
});

it('a journal_lines sort nem lehet módosítani', function () {
    post_raw_entry([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    expect(fn () => DB::update('update journal_lines set debit_minor = 1'))
        ->toThrow(QueryException::class);
});

it('a journal_lines sort nem lehet törölni', function () {
    post_raw_entry([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    expect(fn () => DB::delete('delete from journal_lines'))->toThrow(QueryException::class);
});

it('a tételt sem lehet módosítani vagy törölni', function () {
    post_raw_entry([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    expect(fn () => DB::update('update journal_entries set description = ?', ['átírva']))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::delete('delete from journal_entries'))->toThrow(QueryException::class);
});

it('az append-only a grantben él', function () {
    foreach (['journal_entries', 'journal_lines'] as $table) {
        foreach (['update', 'delete', 'truncate'] as $privilege) {
            /** @var object{granted: bool} $result */
            $result = DB::selectOne(
                'select has_table_privilege(current_user, ?, ?) as granted',
                [$table, $privilege]
            );

            expect($result->granted)->toBeFalse("{$table}: {$privilege} jog van");
        }
    }
});

it('csak létező számlakódra lehet sort írni', function () {
    expect(fn () => post_raw_entry([
        ['account' => '9999', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]))->toThrow(QueryException::class);
});

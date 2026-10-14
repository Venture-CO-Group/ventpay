<?php

declare(strict_types=1);

use App\Support\Database\LivemodePrecondition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U2a (ADR 0004): minden tenant-tábla PONTOSAN egy mód-kategóriában van, a
 * mód-scoped táblán a `livemode` NOT NULL, a meglévő sorokra `false` — és
 * ehhez egyetlen sort sem kellett átírni.
 */
function mode_category_of(string $table): array
{
    $categories = [];

    foreach (['mode_scoped_tables', 'mode_attribute_tables', 'mode_independent_tables'] as $key) {
        if (in_array($table, (array) config("ventpay.tenancy.{$key}"), true)) {
            $categories[] = $key;
        }
    }

    return $categories;
}

function livemode_column(string $table): ?object
{
    return DB::selectOne(
        "select is_nullable, column_default from information_schema.columns
         where table_schema = current_schema() and table_name = ? and column_name = 'livemode'",
        [$table],
    );
}

it('minden tenant-scoped tábla pontosan egy mód-kategóriában van, és fordítva', function () {
    $problems = [];

    foreach ((array) config('ventpay.tenancy.scoped_tables') as $table) {
        $categories = mode_category_of($table);

        if (count($categories) !== 1) {
            $problems[] = $table.': '.(count($categories) === 0 ? 'nincs kategóriában' : implode(', ', $categories));
        }
    }

    foreach (['mode_scoped_tables', 'mode_attribute_tables', 'mode_independent_tables'] as $key) {
        foreach ((array) config("ventpay.tenancy.{$key}") as $table) {
            if (! in_array($table, (array) config('ventpay.tenancy.scoped_tables'), true)) {
                $problems[] = "{$table}: a {$key} listán van, a scoped_tables-ön nincs";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('a mód-scoped táblákon a livemode NOT NULL, false alapértékkel', function () {
    $problems = [];

    foreach ((array) config('ventpay.tenancy.mode_scoped_tables') as $table) {
        $column = livemode_column($table);

        if ($column === null) {
            $problems[] = "{$table}: nincs livemode oszlop";
        } elseif ($column->is_nullable !== 'NO') {
            $problems[] = "{$table}: a livemode nullable";
        } elseif ($table !== 'gateway_customers' && ! str_contains((string) $column->column_default, 'false')) {
            // gateway_customers keeps its column default-less until U2b: an
            // insert that forgets the mode must fail there (security review).
            $problems[] = "{$table}: az alapérték nem false ({$column->column_default})";
        }
    }

    expect($problems)->toBe([]);
});

it('a mód-attribútum táblákon van livemode oszlop, a módfüggetleneken nincs', function () {
    $problems = [];

    foreach ((array) config('ventpay.tenancy.mode_attribute_tables') as $table) {
        if (livemode_column($table) === null) {
            $problems[] = "{$table}: nincs livemode oszlop";
        }
    }

    foreach ((array) config('ventpay.tenancy.mode_independent_tables') as $table) {
        if (livemode_column($table) !== null) {
            $problems[] = "{$table}: módfüggetlen, mégis van livemode oszlopa";
        }
    }

    expect($problems)->toBe([]);
});

it('az előfeltétel megállít, ha bármely fiók vagy ügyfél éles', function () {
    // Az oszlop konstans false alapértéke csak akkor igaz állítás a meglévő
    // sorokra, ha a telepítés soha nem mozgatott valódi pénzt.
    $tenantId = (string) Str::uuid();
    DB::connection('pgsql_owner')->table('tenants')->insert(['id' => $tenantId, 'slug' => 'pre-'.Str::random(5), 'name' => 'Pre', 'timezone' => 'Europe/Budapest', 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => LivemodePrecondition::assert(DB::connection('pgsql_owner'), paymentsLive: false))->not->toThrow(RuntimeException::class);

    DB::connection('pgsql_owner')->table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'provider' => 'stripe', 'livemode' => true,
        'external_account_id' => 'acct_Pr0beLive', 'credential_source' => 'env',
        'display_name' => 'Éles', 'created_at' => now(), 'updated_at' => now(),
    ]);

    try {
        expect(fn () => LivemodePrecondition::assert(DB::connection('pgsql_owner'), paymentsLive: false))->toThrow(RuntimeException::class);
    } finally {
        DB::connection('pgsql_owner')->table('gateway_accounts')->where('tenant_id', $tenantId)->delete();
        DB::connection('pgsql_owner')->table('tenants')->where('id', $tenantId)->delete();
    }
});

it('az előfeltétel megállít, ha a PAYMENTS_LIVE be van kapcsolva', function () {
    expect(fn () => LivemodePrecondition::assert(DB::connection('pgsql_owner'), paymentsLive: true))->toThrow(RuntimeException::class);
});

function livemode_migration(): object
{
    return require base_path('database/migrations/2026_11_13_100000_add_livemode_to_financial_tables.php');
}

it('a migráció befagyasztott táblalistája egyezik a config mód-scoped listájával (+ két attribútum-tábla)', function () {
    $frozen = (new ReflectionClassConstant(livemode_migration(), 'TABLES'))->getValue();
    $expected = [...(array) config('ventpay.tenancy.mode_scoped_tables'), 'invoicer_accounts', 'service_clients'];
    $expected = array_values(array_diff($expected, ['gateway_customers']));

    sort($frozen);
    sort($expected);

    expect($frozen)->toBe($expected);
});

it('az előfeltétel a kényszerített RLS-t a beolvasás idejére feloldja, és visszaállítja', function () {
    // Bérlő nélkül a FORCE RLS a tulajdonost is köti: a sima SELECT nulla
    // sort látna, és az ellenőrzés semmit sem ellenőrizne (review, BLOKKOLÓ).
    $statements = [];
    DB::connection('pgsql_owner')->listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    LivemodePrecondition::assert(DB::connection('pgsql_owner'), paymentsLive: false);

    expect($statements)->toContain('alter table gateway_accounts no force row level security')
        ->and($statements)->toContain('alter table gateway_accounts force row level security')
        ->and($statements)->toContain('alter table gateway_customers no force row level security')
        ->and($statements)->toContain('alter table gateway_customers force row level security');

    $forced = DB::selectOne("select relforcerowsecurity as f from pg_class where relname = 'gateway_accounts'")->f;
    expect((bool) $forced)->toBeTrue();
});

it('a down() megtagadja a visszaállítást, ha bármely táblán éles sor van — az attribútum-táblákon is', function () {
    $owner = DB::connection('pgsql_owner');
    $tenantId = (string) Str::uuid();
    $owner->table('tenants')->insert(['id' => $tenantId, 'slug' => 'dn-'.Str::random(5), 'name' => 'Dn', 'timezone' => 'Europe/Budapest', 'created_at' => now(), 'updated_at' => now()]);
    $owner->table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'provider' => 'null', 'active' => false,
        'display_name' => 'Éles számlázó', 'livemode' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Migrations run as the owner (`migrate --database=pgsql_owner`).
    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');

    try {
        expect(fn () => livemode_migration()->down())->toThrow(RuntimeException::class, 'invoicer_accounts');
        // Semmi nem dőlt el: az oszlopok megvannak.
        expect(livemode_column('journal_lines'))->not->toBeNull();
    } finally {
        DB::setDefaultConnection($default);
        $owner->table('invoicer_accounts')->where('tenant_id', $tenantId)->delete();
        $owner->table('tenants')->where('id', $tenantId)->delete();
    }
});

it('az alkalmazás-szereppel futó őr hangosan megtagad, nem néz át csendben az RLS-en', function () {
    expect(fn () => LivemodePrecondition::anyLive(DB::connection('pgsql'), ['customers']))
        ->toThrow(RuntimeException::class, 'Run this migration as the table owner');
});

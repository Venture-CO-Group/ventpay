<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * @return list<string>
 */
function scoped_tables(): array
{
    /** @var list<string> $tables */
    $tables = config('ventpay.tenancy.scoped_tables');

    return $tables;
}

it('minden tenant-scoped táblán él és kényszerített az RLS', function () {
    $violations = [];

    foreach (scoped_tables() as $table) {
        /** @var object{relrowsecurity: bool, relforcerowsecurity: bool}|null $row */
        $row = DB::selectOne(
            'select relrowsecurity, relforcerowsecurity from pg_class where relname = ?',
            [$table]
        );

        if ($row === null) {
            $violations[] = "{$table}: nincs ilyen tábla";

            continue;
        }

        if (! $row->relrowsecurity) {
            $violations[] = "{$table}: az RLS nincs bekapcsolva";
        }

        // FORCE nélkül a tábla tulajdonosa kimarad a saját policyje alól — és a
        // migrációk tulajdonosként futnak, tehát a teszt zöld lenne, miközben
        // semmit nem bizonyít.
        if (! $row->relforcerowsecurity) {
            $violations[] = "{$table}: az RLS nincs kényszerítve a tulajdonosra";
        }
    }

    expect($violations)->toBe([]);
});

it('minden tenant-scoped táblának van tenant_isolation policyje', function () {
    $missing = [];

    foreach (scoped_tables() as $table) {
        $policies = DB::select('select policyname from pg_policies where tablename = ?', [$table]);
        $names = array_map(fn (object $p): string => (string) $p->policyname, $policies);

        if (! in_array('tenant_isolation', $names, true)) {
            $missing[] = $table;
        }
    }

    expect($missing)->toBe([]);
});

it('a policy írásra is szűr, nem csak olvasásra', function () {
    $withoutCheck = [];

    foreach (scoped_tables() as $table) {
        /** @var object{with_check: string|null}|null $policy */
        $policy = DB::selectOne(
            'select with_check from pg_policies where tablename = ? and policyname = ?',
            [$table, 'tenant_isolation']
        );

        if ($policy === null || $policy->with_check === null) {
            $withoutCheck[] = $table;
        }
    }

    expect($withoutCheck)->toBe([]);
});

it('nincs tenant_id oszlopú tábla a scoped listán kívül', function () {
    $rows = DB::select(
        "select table_name from information_schema.columns
         where table_schema = 'public' and column_name = 'tenant_id'"
    );

    $withTenantId = array_map(fn (object $r): string => (string) $r->table_name, $rows);

    expect(array_values(array_diff($withTenantId, scoped_tables())))->toBe([]);
});

it('az alkalmazás DB role-ja nem kerülheti meg az RLS-t', function () {
    /** @var object{rolbypassrls: bool, rolsuper: bool}|null $role */
    $role = DB::selectOne(
        'select rolbypassrls, rolsuper from pg_roles where rolname = ?',
        [config('ventpay.tenancy.app_role')]
    );

    expect($role)->not->toBeNull('Az alkalmazás DB role-ja nem létezik')
        ->and($role->rolbypassrls)->toBeFalse('A role BYPASSRLS joggal rendelkezik')
        ->and($role->rolsuper)->toBeFalse('A role superuser');
});

it('a tenants tábla nem tenant-scoped', function () {
    expect(scoped_tables())->not->toContain('tenants');
});

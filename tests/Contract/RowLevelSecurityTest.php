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
    // relkind 'r': valódi tábla. A nézetek külön kérdés — rájuk nem az RLS
    // vonatkozik, hanem az alábbi két teszt.
    $rows = DB::select(
        "select c.relname as table_name
           from pg_attribute a
           join pg_class c on c.oid = a.attrelid
           join pg_namespace n on n.oid = c.relnamespace
          where n.nspname = 'public' and a.attname = 'tenant_id'
            and a.attnum > 0 and not a.attisdropped and c.relkind = 'r'"
    );

    $withTenantId = array_map(fn (object $r): string => (string) $r->table_name, $rows);

    expect(array_values(array_diff($withTenantId, scoped_tables())))->toBe([]);
});

it('materializált nézetet az app role nem olvashat', function () {
    // A PostgreSQL a materializált nézetre **nem** alkalmaz row level
    // security-t. Egy olvasható matview ezért minden tenant adatát kiadja,
    // akármilyen policy van a mögötte lévő táblán.
    $readable = [];

    $views = DB::select(
        "select c.relname as name
           from pg_class c join pg_namespace n on n.oid = c.relnamespace
          where n.nspname = 'public' and c.relkind = 'm'"
    );

    foreach ($views as $view) {
        /** @var object{granted: bool} $granted */
        $granted = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [config('ventpay.tenancy.app_role'), (string) $view->name, 'select']
        );

        if ($granted->granted) {
            $readable[] = (string) $view->name;
        }
    }

    expect($readable)->toBe([]);
});

it('a tenant_id oszlopú nézet a session-változóra szűr', function () {
    // Egy nézet a tulajdonos jogaival olvas, tehát a szűrésnek magában a
    // nézetben kell lennie — különben a szűrés nélküli nézet ugyanaz a
    // szivárgás, mint egy olvasható matview.
    $variable = (string) config('ventpay.tenancy.session_variable');
    $unfiltered = [];

    $views = DB::select(
        "select c.relname as name, pg_get_viewdef(c.oid) as definition
           from pg_class c
           join pg_namespace n on n.oid = c.relnamespace
           join pg_attribute a on a.attrelid = c.oid and a.attname = 'tenant_id'
          where n.nspname = 'public' and c.relkind = 'v'"
    );

    foreach ($views as $view) {
        /** @var object{granted: bool} $granted */
        $granted = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [config('ventpay.tenancy.app_role'), (string) $view->name, 'select']
        );

        if ($granted->granted && ! str_contains((string) $view->definition, $variable)) {
            $unfiltered[] = (string) $view->name;
        }
    }

    expect($unfiltered)->toBe([]);
});

it('egyetlen policy sem ad az app role-nak szűrés nélküli hozzáférést', function () {
    // Egy permissive `using (true)` policy VAGY-ként adódik a
    // tenant_isolation mellé, tehát egyetlen ilyen sor kinyitja a táblát.
    $role = (string) config('ventpay.tenancy.app_role');
    $variable = (string) config('ventpay.tenancy.session_variable');
    $open = [];

    foreach (scoped_tables() as $table) {
        // A role-tömb összevetése a PostgreSQL dolga: egy PHP-ban félreolvasott
        // `{ventpay_app}` literál csendben üres listát adna, és a teszt
        // minden policyt átugorva zöld lenne.
        $policies = DB::select(
            "select policyname, qual, with_check, permissive,
                    (roles::text[] && array['public', ?::text]) as applies_to_app
               from pg_policies where schemaname = ? and tablename = ?",
            [$role, 'public', $table]
        );

        foreach ($policies as $policy) {
            if (! $policy->applies_to_app || (string) $policy->permissive !== 'PERMISSIVE') {
                continue;
            }

            foreach (['qual', 'with_check'] as $part) {
                $expression = $policy->{$part};

                if ($expression !== null && ! str_contains((string) $expression, $variable)) {
                    $open[] = "{$table}.{$policy->policyname}.{$part}";
                }
            }
        }
    }

    expect($open)->toBe([]);
});

it('a tényleg csatlakozó DB role nem kerülheti meg az RLS-t', function () {
    // A konfigurált nevet auditálni nem elég: ha a DB_USERNAME egy másik,
    // kiváltságos role-ra kerül, a névre kérdező teszt zöld marad, miközben a
    // határ eltűnt. Ezért a kapcsolat saját current_user-ét kérdezzük.
    /** @var object{me: string, rolbypassrls: bool, rolsuper: bool, rolreplication: bool, memberships: int} $role */
    $role = DB::selectOne(
        'select current_user as me, r.rolbypassrls, r.rolsuper, r.rolreplication,
                (select count(*) from pg_auth_members m where m.member = r.oid) as memberships
         from pg_roles r where r.rolname = current_user'
    );

    expect($role->me)->toBe(config('ventpay.tenancy.app_role'))
        ->and($role->rolbypassrls)->toBeFalse('A kapcsolat role-ja BYPASSRLS joggal rendelkezik')
        ->and($role->rolsuper)->toBeFalse('A kapcsolat role-ja superuser')
        ->and($role->rolreplication)->toBeFalse('A kapcsolat role-ja replikálhat')
        ->and((int) $role->memberships)->toBe(0, 'A kapcsolat role-ja beépített role tagja');
});

it('az app role nem kap jogot a jövőbeli táblákra', function () {
    // ALTER DEFAULT PRIVILEGES esetén minden később létrehozott tábla — köztük
    // az append-only ledger és audit — DML-jogot adna az alkalmazásnak.
    $defaults = DB::select(
        "select defaclacl::text as acl from pg_default_acl d
         join pg_namespace n on n.oid = d.defaclnamespace
         where n.nspname = 'public' and d.defaclobjtype = 'r'"
    );

    $role = (string) config('ventpay.tenancy.app_role');

    $granting = array_values(array_filter(
        array_map(fn (object $d): string => (string) $d->acl, $defaults),
        fn (string $acl): bool => str_contains($acl, $role)
    ));

    expect($granting)->toBe([]);
});

it('a policy tényleg a tenant session-változóra hivatkozik', function () {
    // `using (true)` minden szerkezeti ellenőrzésen átmegy.
    $variable = (string) config('ventpay.tenancy.session_variable');
    $weak = [];

    foreach (scoped_tables() as $table) {
        /** @var object{qual: string|null, with_check: string|null}|null $policy */
        $policy = DB::selectOne(
            'select qual, with_check from pg_policies where tablename = ? and policyname = ?',
            [$table, 'tenant_isolation']
        );

        foreach (['qual', 'with_check'] as $part) {
            if ($policy === null || ! str_contains((string) $policy->{$part}, $variable)) {
                $weak[] = "{$table}.{$part}";
            }
        }
    }

    expect($weak)->toBe([]);
});

it('a tenants táblát az app role nem írhatja át és nem törölheti', function () {
    // Az update és a delete a veszélyes: a PostgreSQL a referenciális
    // integritást az RLS megkerülésével futtatja, tehát egy tenant törlése
    // olyan sorokat kaszkádol, amiket ez a role el sem tud olvasni.
    foreach (['update', 'delete'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['tenants', $privilege]
        );

        expect($result->granted)->toBeFalse("A tenants táblán {$privilege} jog van");
    }

    foreach (['select', 'insert'] as $privilege) {
        /** @var object{granted: bool} $granted */
        $granted = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['tenants', $privilege]
        );

        expect($granted->granted)->toBeTrue("A tenants táblán nincs {$privilege} jog");
    }
});

it('a tenants tábla nem tenant-scoped', function () {
    expect(scoped_tables())->not->toContain('tenants');
});

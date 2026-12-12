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

/**
 * A bérlő-oszlopos táblák, amik szándékosan nincsenek RLS mögött.
 *
 * Pontosan egy van, és a kivételt nem enyhíteni kell, hanem indokolni:
 * `gateway_object_owners` az a tábla, ami megmondja, kié egy szolgáltatói
 * hivatkozás (HUMAN-QUEUE #23). A bejövő webhooknak nincs bérlője — épp azt
 * keresi —, tehát nincs session változó, amire egy policy illeszthetne, és a
 * FORCE RLS a tulajdonost is köti: policy mögött a kérdés megválaszolhatatlan
 * lenne. A tábla ezért a legkevesebbet tartja: egy átlátszatlan hivatkozást,
 * egy típust és egy bérlő-azonosítót. Összeg, ügyfél, payload nincs benne.
 *
 * A `gateway_event_processing` ugyanezért van itt: a `resolved_tenant_id` az,
 * amit a feldolgozó KIDERÍTETT, nem az, akié a sor — és a sor a nyers esemény
 * mellett áll, aminek szintén nincs bérlője. Payloadot nem tart, csak
 * munkaállapotot.
 *
 * A `public_link_routes` (Connect V4c, ADR 0007) ugyanezért: egy tokenes
 * oldal (`/m/pay/{token}`) kérése bérlő nélkül érkezik — csak a token van
 * nála —, és a bérlőt ez a tábla mondja meg a token SHA-256-jából, mielőtt
 * bármi kötve volna. Hash, fajta, azonosító, bérlő és lejárat; a token maga,
 * pénz és vendég soha. Az alkalmazás csak olvas és beszúr: frissítési jog egy
 * idegen bérlő oldalának átirányítása volna.
 *
 * Aki ezt a listát bővíti, ugyanezt a bekezdést tartozik megírni.
 *
 * @var list<string>
 */
const DELIBERATELY_UNSCOPED = ['gateway_object_owners', 'gateway_event_processing', 'public_link_routes'];

it('a szándékosan RLS-en kívüli táblák listája rövid és indokolt', function () {
    expect(DELIBERATELY_UNSCOPED)->toBe(['gateway_object_owners', 'gateway_event_processing', 'public_link_routes']);

    $routeColumns = DB::select(
        "select column_name from information_schema.columns
          where table_schema = 'public' and table_name = 'public_link_routes'"
    );
    expect(array_map(fn (object $c): string => (string) $c->column_name, $routeColumns))
        ->toEqualCanonicalizing(['token_hash', 'kind', 'tenant_id', 'livemode', 'resource_id', 'expires_at', 'created_at']);

    // És tényleg csak azt tartja, amiről a fenti bekezdés szól: egy pénzösszeg
    // vagy egy ügyfél-hivatkozás itt már a tenancy határán kívüli adat lenne.
    $columns = DB::select(
        "select column_name from information_schema.columns
          where table_schema = 'public' and table_name = 'gateway_object_owners'"
    );

    expect(array_map(fn (object $c): string => (string) $c->column_name, $columns))
        ->toEqualCanonicalizing(['provider', 'object_reference', 'object_kind', 'tenant_id', 'created_at']);
});

it('review SHOULD 9: a public_link_routes olvasása nyitott (a token keres), a beszúrás a kötött bérlőre szűr; frissítés és törlés nincs', function () {
    $table = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where relname = 'public_link_routes'");
    expect([(bool) $table->relrowsecurity, (bool) $table->relforcerowsecurity])->toBe([true, true]);

    $policies = collect(DB::select("select policyname, cmd, qual, with_check from pg_policies where tablename = 'public_link_routes'"))
        ->keyBy('cmd');
    $variable = (string) config('ventpay.tenancy.session_variable');

    expect($policies->keys()->sort()->values()->all())->toBe(['INSERT', 'SELECT'])
        ->and((string) $policies['SELECT']->qual)->toBe('true')
        ->and((string) $policies['INSERT']->with_check)->toContain($variable)
        ->and((string) $policies['INSERT']->with_check)->toContain('tenant_id');

    $role = (string) config('ventpay.tenancy.app_role');
    $granted = array_map(fn (object $r): string => strtolower((string) $r->privilege_type), DB::select(
        "select privilege_type from information_schema.role_table_grants where table_name = 'public_link_routes' and grantee = ?",
        [$role],
    ));
    expect($granted)->toEqualCanonicalizing(['select', 'insert']);
});

it('nincs tenant_id oszlopú tábla a scoped listán kívül', function () {
    // relkind 'r': valódi tábla. A nézetek külön kérdés — rájuk nem az RLS
    // vonatkozik, hanem az alábbi két teszt.
    //
    // `like '%tenant_id'`, nem egyenlőség: a `gateway_event_processing`
    // `resolved_tenant_id`-je ugyanúgy bérlő-azonosító egy RLS nélküli
    // táblán, és a szó szerinti névre szűrő lekérdezés nem is látta. Egy
    // átkeresztelt oszlop nem kerülheti meg ezt az őrt.
    $rows = DB::select(
        "select c.relname as table_name
           from pg_attribute a
           join pg_class c on c.oid = a.attrelid
           join pg_namespace n on n.oid = c.relnamespace
          where n.nspname = 'public' and a.attname like '%tenant_id'
            and a.attnum > 0 and not a.attisdropped and c.relkind = 'r'"
    );

    $withTenantId = array_map(fn (object $r): string => (string) $r->table_name, $rows);

    expect(array_values(array_diff($withTenantId, scoped_tables(), DELIBERATELY_UNSCOPED)))->toBe([]);
});

/**
 * Materialized views the application role can read.
 *
 * PostgreSQL applies no row level security to a materialized view: a readable
 * one hands out every tenant's rows, whatever policy guards the table behind
 * it.
 *
 * @return list<string>
 */
function app_readable_matviews(): array
{
    $rows = DB::select(
        "select c.relname as name
           from pg_class c join pg_namespace n on n.oid = c.relnamespace
          where n.nspname = 'public' and c.relkind = 'm'
            and has_table_privilege(?, c.oid, 'select')",
        [config('ventpay.tenancy.app_role')]
    );

    return array_map(fn (object $row): string => (string) $row->name, $rows);
}

/**
 * Views the application role can read that derive — through any chain — from a
 * tenant-scoped table, and do not filter on the tenant session variable.
 *
 * The chain matters: `ledger_balances` reads a materialized view, which reads
 * `journal_lines`. Looking only for a `tenant_id` column would also miss a
 * reporting view that leaks another tenant's numbers without naming the
 * column at all.
 *
 * @return list<string>
 */
function unfiltered_derived_views(): array
{
    $variable = (string) config('ventpay.tenancy.session_variable');

    return array_values(array_map(
        fn (object $row): string => (string) $row->name,
        array_filter(
            derived_views(),
            fn (object $row): bool => ! str_contains((string) $row->definition, $variable)
        )
    ));
}

/**
 * @return list<string>
 */
function derived_view_names(): array
{
    return array_map(fn (object $row): string => (string) $row->name, derived_views());
}

/**
 * @return list<object{name: string, definition: string}>
 */
function derived_views(): array
{
    /** @var list<object{name: string, definition: string}> $rows */
    $rows = DB::select(
        "with recursive edges as (
             select v.oid as dependent, t.oid as source
               from pg_rewrite r
               join pg_depend d on d.classid = 'pg_rewrite'::regclass and d.objid = r.oid
                                and d.refclassid = 'pg_class'::regclass
               join pg_class v on v.oid = r.ev_class
               join pg_class t on t.oid = d.refobjid
              where v.oid <> t.oid and t.relkind in ('r', 'v', 'm')
         ),
         reach as (
             select dependent, source from edges
             union
             select e.dependent, r.source from edges e join reach r on r.dependent = e.source
         )
         select distinct c.relname as name, pg_get_viewdef(c.oid) as definition
           from reach x
           join pg_class c on c.oid = x.dependent
           join pg_class s on s.oid = x.source
           join pg_namespace n on n.oid = c.relnamespace
          where c.relkind = 'v' and n.nspname = 'public'
            and s.relname = any(string_to_array(?, ','))
            and has_table_privilege(?, c.oid, 'select')",
        [implode(',', scoped_tables()), config('ventpay.tenancy.app_role')]
    );

    return $rows;
}

it('materializált nézetet az app role nem olvashat', function () {
    expect(app_readable_matviews())->toBe([]);
});

it('a scoped táblából származó nézet a session-változóra szűr', function () {
    expect(unfiltered_derived_views())->toBe([]);
});

it('a matview-őr tényleg elsül — telepített sértéssel', function () {
    // Negatív kontroll. Egy biztonsági ellenőrzés, ami sosem mondott nemet,
    // nem ellenőrzés: egy elrontott relkind vagy egy elgépelt oszlopnév
    // csendben, üres listával lenne zöld.
    $owner = DB::connection('pgsql_owner');
    $role = (string) config('ventpay.tenancy.app_role');

    $owner->statement('create materialized view ventpay_leak_probe as select 1 as x');
    $owner->statement("grant select on ventpay_leak_probe to {$role}");

    try {
        expect(app_readable_matviews())->toContain('ventpay_leak_probe');
    } finally {
        $owner->statement('drop materialized view ventpay_leak_probe');
    }

    expect(app_readable_matviews())->toBe([]);
});

it('a nézet-őr tényleg elsül — telepített sértéssel', function () {
    $owner = DB::connection('pgsql_owner');
    $role = (string) config('ventpay.tenancy.app_role');

    // Szándékosan `tenant_id` oszlop nélkül és két lépés távolságra a scoped
    // táblától: pontosan az az alak, amit egy oszlopnévre néző ellenőrzés
    // elszalasztana.
    $owner->statement(
        'create view ventpay_leak_view as
         select account_code, sum(balance_minor) as balance_minor
           from ledger_balances_snapshot group by account_code'
    );
    $owner->statement("grant select on ventpay_leak_view to {$role}");

    try {
        expect(unfiltered_derived_views())->toContain('ventpay_leak_view');
    } finally {
        $owner->statement('drop view ventpay_leak_view');
    }

    expect(unfiltered_derived_views())->toBe([]);
});

/**
 * Policies that give the application role unfiltered access to a scoped table.
 *
 * A permissive `using (true)` row ORs with tenant_isolation, so one of them
 * opens the whole table.
 *
 * @return list<string>
 */
function unfiltered_app_policies(): array
{
    $role = (string) config('ventpay.tenancy.app_role');
    $variable = (string) config('ventpay.tenancy.session_variable');
    $open = [];

    foreach (scoped_tables() as $table) {
        // A role-tömb összevetése a PostgreSQL dolga: egy PHP-ban félreolvasott
        // `{ventpay_app}` literál csendben üres listát adna, és az ellenőrzés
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

    return $open;
}

it('egyetlen policy sem ad az app role-nak szűrés nélküli hozzáférést', function () {
    expect(unfiltered_app_policies())->toBe([]);
});

it('a származtatott nézet kötés nélkül egy sort sem ad', function () {
    // A definíció szövegének vizsgálata lint, nem bizonyíték: egy
    // `where tenant_id = … or true` is tartalmazza a változót. Ez a viselkedést
    // méri minden app role által olvasható, scoped táblából származó nézeten.
    // (A `ledger_balances` adatos változata a LedgerBalancesTest-ben van, ahol
    // van mit visszatartani.)
    $variable = (string) config('ventpay.tenancy.session_variable');

    DB::statement('select set_config(?, ?, false)', [$variable, '']);

    $views = derived_view_names();

    // Ha a lista üresre romlik (elrontott bejárás), a ciklus némán zöld lenne.
    expect($views)->toContain('ledger_balances');

    $leaking = [];

    foreach ($views as $view) {
        if ((int) DB::table($view)->count() > 0) {
            $leaking[] = $view;
        }
    }

    expect($leaking)->toBe([]);
});

it('a policy-őr tényleg elsül — telepített sértéssel', function () {
    $owner = DB::connection('pgsql_owner');
    $role = (string) config('ventpay.tenancy.app_role');

    $owner->statement("create policy ventpay_leak_policy on service_clients for select to {$role} using (true)");

    try {
        expect(unfiltered_app_policies())->toContain('service_clients.ventpay_leak_policy.qual');
    } finally {
        $owner->statement('drop policy ventpay_leak_policy on service_clients');
    }

    expect(unfiltered_app_policies())->toBe([]);
});

it('a tényleg csatlakozó DB role nem kerülheti meg az RLS-t', function () {
    // A konfigurált nevet auditálni nem elég: ha a DB_USERNAME egy másik,
    // kiváltságos role-ra kerül, a névre kérdező teszt zöld marad, miközben a
    // határ eltűnt. Ezért a kapcsolat saját current_user-ét kérdezzük.
    /** @var object{me: string, login: string, rolbypassrls: bool, rolsuper: bool, rolreplication: bool, memberships: int} $role */
    $role = DB::selectOne(
        'select current_user as me, session_user as login, r.rolbypassrls, r.rolsuper, r.rolreplication,
                (select count(*) from pg_auth_members m where m.member = r.oid) as memberships
         from pg_roles r where r.rolname = current_user'
    );

    expect($role->me)->toBe(config('ventpay.tenancy.app_role'))
        // session_user as well as current_user: the journal's removal guard
        // asks session_user, because inside a cascading delete current_user is
        // already the table owner. An owner login with `set role ventpay_app`
        // — a common pooling arrangement — would leave every other assertion
        // here green while quietly disarming that guard.
        ->and($role->login)->toBe(
            config('ventpay.tenancy.app_role'),
            'A kapcsolat owner-loginnal és SET ROLE-lal él: a journal törlés-őre session_user-t néz'
        )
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

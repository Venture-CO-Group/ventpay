<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

// Committed, not rolled back: the owner connection reads what the application
// role wrote, and an open test transaction would block it.
uses(CommitsToDatabase::class);

beforeEach(function () {
    $this->useCommittedSchema();
});

afterEach(function () {
    $this->clearCommittedData();
});

/**
 * U2b (ADR 0004, release B): a mód-scoped táblán a `livemode` alapértéke a
 * session-változó, és egy RESTRICTIVE `mode_isolation` policy a
 * `tenant_isolation` mellé ÉS-eli a módot — olvasásra és írásra is. Negatív
 * kontrollal: a másik mód sora nem látszik, és nem is írható.
 */
function mode_scoped_tables(): array
{
    return (array) config('ventpay.tenancy.mode_scoped_tables');
}

function mode_isolation_tenant(): string
{
    $tenantId = (string) Str::uuid();
    DB::connection('pgsql_owner')->table('tenants')->insert([
        'id' => $tenantId, 'slug' => 'mi-'.Str::random(6), 'name' => 'Mode isolation',
        'timezone' => 'Europe/Budapest', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $tenantId;
}

function mode_isolation_customer(string $name, ?bool $livemode = null): string
{
    $id = (string) Str::uuid();
    $row = ['id' => $id, 'tenant_id' => app(TenantContext::class)->id(), 'name' => $name, 'created_at' => now(), 'updated_at' => now()];

    if ($livemode !== null) {
        $row['livemode'] = $livemode;
    }

    DB::table('customers')->insert($row);

    return $id;
}

it('minden mód-scoped tábla livemode alapértéke a session-változó', function () {
    $problems = [];

    foreach (mode_scoped_tables() as $table) {
        $column = DB::selectOne(
            "select column_default from information_schema.columns
              where table_schema = current_schema() and table_name = ? and column_name = 'livemode'",
            [$table],
        );

        if ($column === null) {
            $problems[] = "{$table}: nincs livemode oszlop";
        } elseif (! str_contains((string) $column->column_default, "current_setting('ventpay.livemode'")) {
            $problems[] = "{$table}: az alapérték nem a session-változó ({$column->column_default})";
        }
    }

    expect($problems)->toBe([]);
});

it('minden mód-scoped táblán van restrictive mode_isolation policy az alkalmazás-szerepre, írásra is', function () {
    $role = (string) config('ventpay.tenancy.app_role');
    $problems = [];

    foreach (mode_scoped_tables() as $table) {
        $policy = DB::selectOne(
            "select permissive, roles::text as roles, qual, with_check from pg_policies
              where tablename = ? and policyname = 'mode_isolation'",
            [$table],
        );

        if ($policy === null) {
            $problems[] = "{$table}: nincs mode_isolation policy";

            continue;
        }

        if ($policy->permissive !== 'RESTRICTIVE') {
            // Permissive-ként VAGY-olódna a tenant_isolation-nel: a policy
            // kinyitná a táblát, nem szűkítené.
            $problems[] = "{$table}: a policy nem restrictive";
        }

        if ($policy->roles !== '{'.$role.'}') {
            $problems[] = "{$table}: a policy szerepe {$policy->roles}";
        }

        foreach (['qual', 'with_check'] as $clause) {
            if (! str_contains((string) $policy->{$clause}, 'ventpay.livemode')) {
                $problems[] = "{$table}: a {$clause} nem a módra szűr";
            }
        }
    }

    expect($problems)->toBe([]);
});

it('a módfüggetlen és az attribútum-táblákon nincs mode_isolation policy', function () {
    $tables = [...(array) config('ventpay.tenancy.mode_independent_tables'), ...(array) config('ventpay.tenancy.mode_attribute_tables')];

    $withPolicy = array_values(array_filter($tables, fn (string $table): bool => DB::selectOne(
        "select 1 as x from pg_policies where tablename = ? and policyname = 'mode_isolation'",
        [$table],
    ) !== null));

    expect($withPolicy)->toBe([]);
});

it('a beírt sor a kötött módot kapja, és a másik módból nem látszik', function () {
    $tenantId = mode_isolation_tenant();
    $tenants = app(TenantContext::class);

    $test = $tenants->runFor($tenantId, fn (): string => mode_isolation_customer('Teszt Kft.'), Mode::Test);
    $live = $tenants->runFor($tenantId, fn (): string => mode_isolation_customer('Éles Kft.'), Mode::Live);

    $owner = DB::connection('pgsql_owner');
    $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenantId]);
    $labels = $owner->table('customers')->where('tenant_id', $tenantId)->pluck('livemode', 'id')->all();
    $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', '']);

    expect($labels)->toEqual([$test => false, $live => true]);

    expect($tenants->runFor($tenantId, fn (): array => DB::table('customers')->pluck('id')->all(), Mode::Test))->toBe([$test])
        ->and($tenants->runFor($tenantId, fn (): array => DB::table('customers')->pluck('id')->all(), Mode::Live))->toBe([$live]);
});

it('negatív kontroll: a másik mód sora nem írható, nem módosítható és nem törölhető', function () {
    $tenantId = mode_isolation_tenant();
    $tenants = app(TenantContext::class);

    $live = $tenants->runFor($tenantId, fn (): string => mode_isolation_customer('Éles Kft.'), Mode::Live);

    $tenants->runFor($tenantId, function () use ($live): void {
        // Explicit éles címke teszt módban: a WITH CHECK visszautasítja.
        expect(fn () => mode_isolation_customer('Csempészett', livemode: true))
            ->toThrow(QueryException::class, 'row-level security');

        // A másik mód sora a policy szerint nem létezik.
        expect(DB::table('customers')->where('id', $live)->update(['name' => 'Átírva']))->toBe(0)
            ->and(DB::table('customers')->where('id', $live)->delete())->toBe(0);
    }, Mode::Test);

    // És átcímkézni sem lehet egy teszt sort élessé.
    $test = $tenants->runFor($tenantId, fn (): string => mode_isolation_customer('Teszt Kft.'), Mode::Test);
    $tenants->runFor($tenantId, function () use ($test): void {
        expect(fn () => DB::table('customers')->where('id', $test)->update(['livemode' => true]))
            ->toThrow(QueryException::class, 'row-level security');
    }, Mode::Test);

    expect($tenants->runFor($tenantId, fn () => DB::table('customers')->where('id', $live)->value('name'), Mode::Live))->toBe('Éles Kft.');
});

it('mód nélküli beírás hangos hiba, nem csendes teszt sor', function () {
    // A tulajdonos a policy alól kiesik, de a session-változó alapértéke őt is
    // köti: bérlő mód nélkül → NULL → NOT NULL-sértés.
    $tenantId = mode_isolation_tenant();
    $owner = DB::connection('pgsql_owner');

    $owner->statement('select set_config(?, ?, false), set_config(?, ?, false)', ['ventpay.tenant_id', $tenantId, 'ventpay.livemode', '']);

    expect(fn () => $owner->table('customers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'name' => 'Mód nélkül', 'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'not-null');

    $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', '']);
});

it('a ledger-egyenleg nézete a módra is szűr, a pillanatkép módonként kulcsolt', function () {
    $key = DB::selectOne(
        "select indexdef from pg_indexes where tablename = 'ledger_balances_snapshot' and indexname = 'ledger_balances_snapshot_key'"
    );
    expect((string) $key?->indexdef)->toContain('(tenant_id, livemode, account_code, currency)');

    $view = DB::selectOne("select definition from pg_views where viewname = 'ledger_balances'");
    expect((string) $view?->definition)->toContain('ventpay.livemode')->toContain('ventpay.tenant_id');
});

it('a migráció befagyasztott listája egyezik a config mód-scoped listájával', function () {
    $migration = require base_path('database/migrations/2026_11_14_100000_isolate_financial_tables_by_mode.php');
    $frozen = (new ReflectionClassConstant($migration, 'TABLES'))->getValue();
    // Tables born mode-scoped AFTER that migration — created with their own
    // ModePolicy::apply(), not converted by it.
    $expected = array_values(array_diff(mode_scoped_tables(), BORN_MODE_SCOPED));

    sort($frozen);
    sort($expected);

    expect($frozen)->toBe($expected);
});

/*
 * U2b-2 (ADR 0004 §5, §6): a világ a kulcsokban is. Egy üzleti azonosító
 * világonként egyedi, és a kritikus éleken a gyerek a szülőt a világával
 * együtt nevezi meg — az FK az RLS-t megkerülve ellenőriz, így enélkül egy
 * teszt sor éles szülőre mutathatna.
 */
it('a kritikus éleken világot is tartalmazó, érvényesített idegen kulcs van', function () {
    $migration = require base_path('database/migrations/2026_11_15_100000_key_financial_tables_by_mode.php');
    $problems = [];

    foreach ($migration::EDGES as [$child, $column, $parent]) {
        $fk = DB::selectOne(
            'select convalidated, pg_get_constraintdef(oid) as def from pg_constraint where conrelid = ?::regclass and conname = ?',
            [$child, "{$child}_{$column}_same_mode"],
        );

        if ($fk === null) {
            $problems[] = "{$child}.{$column}: nincs világ-tudatos FK";
        } elseif (! $fk->convalidated) {
            $problems[] = "{$child}.{$column}: az FK nincs érvényesítve";
        } elseif (! str_contains($fk->def, "(tenant_id, livemode, {$column}) REFERENCES {$parent}(tenant_id, livemode, id)")) {
            $problems[] = "{$child}.{$column}: {$fk->def}";
        }
    }

    expect($problems)->toBe([]);
});

it('az üzleti kulcsok világonként egyediek', function () {
    foreach ([
        'customers' => '(tenant_id, livemode, external_ref)',
        'idempotency_keys' => '(tenant_id, livemode, idempotency_key)',
        'gateway_accounts' => '(tenant_id, provider, livemode)',
    ] as $table => $columns) {
        $defs = array_map(fn (object $r): string => (string) $r->def, DB::select(
            "select pg_get_constraintdef(oid) as def from pg_constraint where conrelid = ?::regclass and contype = 'u'",
            [$table],
        ));

        expect($defs)->toContain("UNIQUE {$columns}");
    }
});

it('ugyanaz a külső hivatkozás a két világban két ügyfél, egy világon belül ütközés', function () {
    $tenantId = mode_isolation_tenant();
    $tenants = app(TenantContext::class);
    $insert = fn (): bool => DB::table('customers')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'external_ref' => 'app:42', 'name' => 'Ugyanaz', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tenants->runFor($tenantId, $insert, Mode::Test);
    $tenants->runFor($tenantId, $insert, Mode::Live);

    expect(fn () => $tenants->runFor($tenantId, $insert, Mode::Test))->toThrow(QueryException::class, 'unique');
});

it('negatív kontroll: teszt sor nem hivatkozhat éles szülőre, a policyt megkerülő tulajdonosként sem', function () {
    $tenantId = mode_isolation_tenant();
    $live = app(TenantContext::class)->runFor($tenantId, fn (): string => mode_isolation_customer('Éles Kft.'), Mode::Live);
    $owner = DB::connection('pgsql_owner');

    $owner->statement('select set_config(?, ?, false), set_config(?, ?, false)', ['ventpay.tenant_id', $tenantId, 'ventpay.livemode', 'false']);

    try {
        expect(fn () => $owner->table('payment_methods')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'customer_id' => $live, 'provider' => 'stripe',
            'gateway_token' => 'pm_cross_world', 'created_at' => now(), 'updated_at' => now(),
        ]))->toThrow(QueryException::class, 'payment_methods_customer_id_same_mode');
    } finally {
        $owner->statement('select set_config(?, ?, false), set_config(?, ?, false)', ['ventpay.tenant_id', '', 'ventpay.livemode', '']);
    }
});

/*
 * U2b-2 review (BLOKKOLÓ): a katalógus MINDEN egyedi indexe egy mód-scoped
 * táblán vagy tartalmazza a világot, vagy egy világhoz kötött szülő
 * azonosítóján, egy globális sorszámon, illetve egy szolgáltatói (világonként
 * eleve különböző) azonosítón áll — és akkor itt, indokkal, szerepel. Egy új
 * kulcs, ami egyik sem, ezen bukik.
 */
const WORLD_FREE_KEYS = [
    // Szülő-azonosítón: a szülő egy világé, tehát a kulcs is.
    'billing_document_credits_one_per_operation', 'billing_document_lines_numbered', 'billing_documents_one_live_per_period',
    'billing_run_items_one_per_subscription', 'customer_billing_profiles_tenant_id_customer_id_unique',
    'discounts_tenant_id_subscription_id_coupon_id_unique', 'dunning_attempts_one_per_number', 'dunning_processes_one_per_document',
    'entitlement_snapshots_one_per_version', 'fiscal_buyers_tenant_id_customer_id_unique', 'fiscal_document_attempts_one_per_number',
    'fiscal_documents_one_per_credit', 'fiscal_documents_one_per_kind', 'journal_entries_one_reversal',
    'journal_lines_journal_entry_id_line_number_unique', 'payment_attempts_tenant_id_payment_id_ordinal_unique',
    'payments_one_live_per_document', 'reconciliation_items_distinct', 'refunds_tenant_id_payment_id_ordinal_unique',
    'subscription_items_subscription_id_price_id_unique', 'subscription_phases_one_open', 'subscription_schedules_one_pending',
    'tax_determinations_one_per_document', 'tax_identities_tenant_id_customer_id_kind_unique', 'token_allocations_one_per_pair',
    'token_transactions_one_lot_per_document', 'token_wallets_tenant_id_customer_id_product_key_unique',
    'webhook_deliveries_one_per_event', 'usage_reference_digests_pkey',
    // Belső, egyedi azonosítóból képzett kulcs (dokumentum- vagy eseményazonosító).
    'fiscal_documents_idempotency', 'journal_entries_one_per_source_event',
    // A szolgáltató azonosítója, ami világonként eleve más (cs_test_ / cs_live_, pm_, dp_).
    'checkout_sessions_provider_gateway_reference_unique', 'disputes_tenant_id_gateway_reference_unique',
    'payment_methods_tenant_id_provider_gateway_token_unique',
    // Egy 256 bites véletlen token hash-e (M7.6, ADR 0007): globálisan egyedi,
    // világtól függetlenül — két világban azonos token nem lehet.
    'card_update_links_token_hash_unique',
    // The same for the document links (M7.7, ADR 0007).
    'document_links_token_hash_unique',
    // Globális sorszám vagy azonosító.
    'billing_documents_id_currency_unique', 'journal_entries_sequence_unique', 'outbox_events_sequence_unique',
    'payment_methods_sequence_unique', 'subscription_events_sequence_unique', 'subscription_phases_ordinal_unique',
    'token_transactions_sequence_unique',
];

it('minden egyedi index egy mód-scoped táblán világ-tudatos, vagy indokkal a kivételek között', function () {
    $tables = mode_scoped_tables();
    $rows = DB::select(
        'select c.relname as table_name, i.relname as index_name, pg_get_indexdef(ix.indexrelid) as def
           from pg_index ix join pg_class i on i.oid = ix.indexrelid join pg_class c on c.oid = ix.indrelid
          where ix.indisunique and c.relname = any(?::text[])',
        ['{'.implode(',', $tables).'}'],
    );

    $unaccounted = [];

    foreach ($rows as $row) {
        $def = (string) $row->def;
        $identity = preg_match('/USING btree \((id|tenant_id, id)\)$/', $def) === 1;

        if ($identity || str_contains($def, 'livemode') || in_array($row->index_name, WORLD_FREE_KEYS, true)) {
            continue;
        }

        $unaccounted[] = "{$row->table_name}.{$row->index_name}";
    }

    expect($unaccounted)->toBe([]);
});

it('ugyanaz a fogyasztási kulcs a két világban két tétel — egy világon belül ütközés', function () {
    $def = (string) DB::selectOne("select indexdef from pg_indexes where indexname = 'token_transactions_one_per_consumption_key'")->indexdef;
    $window = (string) DB::selectOne("select indexdef from pg_indexes where indexname = 'reconciliation_runs_window'")->indexdef;

    expect($def)->toContain('(tenant_id, livemode, consumption_key)')->toContain('WHERE (consumption_key IS NOT NULL)')
        ->and($window)->toContain('(tenant_id, livemode, provider, period_start, period_end, currency)');
});

it('a világ-tudatos FK érvényesítése a FORCE RLS-t mindkét táblán feloldja, és visszaállítja (v1.6.0 deploy)', function () {
    // Nem superuser tulajdonossal (az élesben ilyen) a FORCE RLS a tulajdonost
    // is köti: bérlő nélkül a szülő ÜRESNEK látszott, és a VALIDATE minden
    // meglévő sort szabálysértőnek mondott. Dev és CI tulajdonosa superuser,
    // ott ez nem látszik — ezért itt az utasítások sorrendjét mérjük.
    $owner = DB::connection('pgsql_owner');
    $statements = [];
    $owner->listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    $default = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');

    try {
        (require base_path('database/migrations/2026_11_15_100000_key_financial_tables_by_mode.php'))->up();
    } finally {
        DB::setDefaultConnection($default);
    }

    $at = fn (string $sql): int|false => array_search($sql, $statements, true);

    $validate = $at('alter table journal_lines validate constraint journal_lines_journal_entry_id_same_mode');
    expect($validate)->not->toBeFalse()
        ->and($at('alter table journal_lines no force row level security'))->toBeLessThan($validate)
        ->and($at('alter table journal_entries no force row level security'))->toBeLessThan($validate);

    $restored = array_keys($statements, 'alter table journal_entries force row level security', true);
    expect(max($restored))->toBeGreaterThan($validate);

    foreach (['journal_lines', 'journal_entries', 'customers', 'payments'] as $table) {
        expect((bool) DB::selectOne('select relforcerowsecurity as f from pg_class where relname = ?', [$table])->f)->toBeTrue();
    }
});

<?php

declare(strict_types=1);

use App\Support\Database\LivemodePrecondition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The test and live worlds in the keys (ADR 0004 §5, §6, §7 — U2b-2).
 *
 *  1. `gateway_events.livemode`: the world of the endpoint secret that
 *     verified the event — the processor binds it. A constant default, so a
 *     catalogue entry and no rewrite; every existing event was signed with the
 *     one (test) secret there was.
 *  2. Business keys gain the world: an external ref, an idempotency key and a
 *     provider account are unique per world, not per tenant — the same
 *     consumer app sends the same ref to both.
 *  3. Cross-world references, refused by the schema. A foreign key is checked
 *     past row level security, so a test row could otherwise point at a live
 *     parent. On the critical edges the parent gets `unique (tenant_id,
 *     livemode, id)` and the child a foreign key on the same three columns.
 *
 * Indexes are built CONCURRENTLY and attached with `USING INDEX`; the foreign
 * keys arrive NOT VALID and are validated separately, so no step holds a
 * table's writers off for longer than a catalogue change. Not in a
 * transaction (CONCURRENTLY refuses one); every step is idempotent, so a run
 * that stopped halfway resumes.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** [table, old constraint, new constraint, new columns] */
    private const BUSINESS_KEYS = [
        ['customers', 'customers_tenant_id_external_ref_unique', 'customers_tenant_livemode_external_ref_unique', 'tenant_id, livemode, external_ref', 'tenant_id, external_ref'],
        ['idempotency_keys', 'idempotency_keys_tenant_id_idempotency_key_unique', 'idempotency_keys_tenant_livemode_key_unique', 'tenant_id, livemode, idempotency_key', 'tenant_id, idempotency_key'],
        ['gateway_accounts', 'gateway_accounts_tenant_id_provider_unique', 'gateway_accounts_tenant_provider_livemode_unique', 'tenant_id, provider, livemode', 'tenant_id, provider'],
    ];

    /** Parents that a child names together with its world. */
    private const PARENTS = ['customers', 'journal_entries', 'payments'];

    /** [child, column, parent] */
    public const EDGES = [
        ['journal_lines', 'journal_entry_id', 'journal_entries'],
        ['subscriptions', 'customer_id', 'customers'],
        ['payments', 'customer_id', 'customers'],
        ['refunds', 'payment_id', 'payments'],
        ['billing_documents', 'customer_id', 'customers'],
        ['payment_methods', 'customer_id', 'customers'],
    ];

    public function up(): void
    {
        $this->refuseApplicationRole();

        $this->step('alter table gateway_events add column if not exists livemode boolean not null default false');

        foreach (self::BUSINESS_KEYS as [$table, $old, $new, $columns]) {
            $this->swapUnique($table, $old, $new, $columns);
        }

        foreach (self::PARENTS as $parent) {
            $name = "{$parent}_tenant_livemode_id_unique";
            DB::statement("create unique index concurrently if not exists {$name} on {$parent} (tenant_id, livemode, id)");
            $this->step(fn () => $this->constraintExists($parent, $name) ? null
                : DB::statement("alter table {$parent} add constraint {$name} unique using index {$name}"));
        }

        foreach (self::EDGES as [$child, $column, $parent]) {
            $name = "{$child}_{$column}_same_mode";
            $this->step(fn () => $this->constraintExists($child, $name) ? null
                : DB::statement(
                    "alter table {$child} add constraint {$name}
                     foreign key (tenant_id, livemode, {$column}) references {$parent} (tenant_id, livemode, id) not valid"
                ));
            // Validation takes only SHARE UPDATE EXCLUSIVE: writers go on. The
            // lock timeout keeps it from queueing behind a long transaction.
            //
            // FORCE lifted for the length of the check, on both tables, and
            // restored in the same transaction (v1.6.0 deploy, measured): the
            // check reads as the owner, FORCE ROW LEVEL SECURITY binds the
            // owner, and with no tenant bound the parent looked EMPTY — every
            // existing line "violated" the key. Dev and CI never show it, their
            // owner is a superuser; the same lesson as PR #101 and U2a.
            $this->step(function () use ($child, $parent, $name): void {
                foreach (array_unique([$child, $parent]) as $table) {
                    DB::statement("alter table {$table} no force row level security");
                }

                DB::statement("alter table {$child} validate constraint {$name}");

                foreach (array_unique([$child, $parent]) as $table) {
                    DB::statement("alter table {$table} force row level security");
                }
            });
        }
    }

    public function down(): void
    {
        $this->refuseApplicationRole();

        // Forward only once anything is live: the old keys would let the two
        // worlds collide, and the column on the events is what routes them.
        $live = LivemodePrecondition::anyLive(DB::connection(), ['customers', 'idempotency_keys', 'gateway_accounts', 'journal_entries', 'payments']);

        if ($live !== null || DB::table('gateway_events')->where('livemode', true)->exists()) {
            throw new RuntimeException('Refusing to drop the mode keys: '.($live ?? 'gateway_events').' holds live rows.');
        }

        foreach (array_reverse(self::EDGES) as [$child, $column]) {
            $this->step("alter table {$child} drop constraint if exists {$child}_{$column}_same_mode");
        }

        foreach (self::PARENTS as $parent) {
            $this->step("alter table {$parent} drop constraint if exists {$parent}_tenant_livemode_id_unique");
        }

        foreach (array_reverse(self::BUSINESS_KEYS) as [$table, $old, $new, , $oldColumns]) {
            $this->swapUnique($table, $new, $old, $oldColumns);
        }

        $this->step('alter table gateway_events drop column if exists livemode');
    }

    private function swapUnique(string $table, string $from, string $to, string $columns): void
    {
        DB::statement("create unique index concurrently if not exists {$to} on {$table} ({$columns})");

        $this->step(function () use ($table, $from, $to): void {
            DB::statement("alter table {$table} drop constraint if exists {$from}");

            if (! $this->constraintExists($table, $to)) {
                DB::statement("alter table {$table} add constraint {$to} unique using index {$to}");
            }
        });
    }

    private function constraintExists(string $table, string $name): bool
    {
        return DB::selectOne(
            'select 1 as x from pg_constraint where conrelid = ?::regclass and conname = ?',
            [$table, $name],
        ) !== null;
    }

    /** One short transaction with a 2 s lock timeout and a bounded retry, as in U2a. */
    private function step(string|Closure $work): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use ($work): void {
                    DB::statement("set local lock_timeout = '2s'");
                    is_string($work) ? DB::statement($work) : $work();
                });

                return;
            } catch (QueryException $exception) {
                if (! in_array($exception->getCode(), ['55P03', '40P01'], true) || $attempt >= 5) {
                    throw $exception;
                }

                usleep($attempt * 500_000);
            }
        }
    }

    private function refuseApplicationRole(): void
    {
        if ((string) DB::selectOne('select current_user as me')->me === (string) Config::get('ventpay.tenancy.app_role')) {
            throw new RuntimeException('Refusing to migrate as the application role. Use --database=pgsql_owner.');
        }
    }
};

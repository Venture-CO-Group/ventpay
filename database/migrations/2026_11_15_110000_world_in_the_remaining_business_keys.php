<?php

declare(strict_types=1);

use App\Support\Database\LivemodePrecondition;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The world in every business key that does not hang off a world-bound
 * parent (ADR 0004 §6, U2b-2 review, BLOCKING).
 *
 * A key on a parent's id — a document, a subscription, a payment — is already
 * one world's: the parent belongs to one. These keys are not. They are made of
 * a calendar (a closed month, a scheduled run, a reconciliation window) or of
 * what a caller sends (an idempotency key, a consumption key, a usage
 * reference). Without the world, the test run of a window blocks the live run
 * of the same window on a row it cannot see, and a consumer that reuses a key
 * across worlds gets a 500 that tells it the other world has the key.
 *
 * Each key keeps its NAME, so nothing that names it changes: the new index is
 * built CONCURRENTLY under a temporary name, checked VALID, and only then takes
 * the old one's place — as a constraint if the old one was a constraint, as an
 * index otherwise (the partial ones). A run that stopped halfway resumes.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    /** The keys, by name; `tests/Contract/ModeIsolationTest.php` holds the rest of the catalogue to account. */
    public const KEYS = [
        'accounting_periods_one_standing_close',
        'billing_runs_one_per_schedule',
        'checkout_sessions_tenant_id_idempotency_key_unique',
        'invoice_previews_tenant_id_kind_external_id_unique',
        'mail_dispatches_tenant_id_idempotency_key_unique',
        'outbox_events_tenant_id_dedupe_key_unique',
        'payment_attempts_tenant_id_idempotency_key_unique',
        'payouts_one_per_operation',
        'reconciliation_runs_window',
        'refunds_tenant_id_idempotency_key_unique',
        'token_compacted_keys_tenant_id_key_digest_unique',
        'token_transactions_one_per_consumption_key',
        'usage_reference_digests_one_per_reference',
    ];

    public function up(): void
    {
        $this->refuseApplicationRole();

        foreach (self::KEYS as $name) {
            $this->rebuild($name, fn (string $definition): string => preg_replace('/\(tenant_id, /', '(tenant_id, livemode, ', $definition, 1) ?? $definition);
        }
    }

    public function down(): void
    {
        $this->refuseApplicationRole();

        $tables = array_values(array_unique(array_map(fn (string $name): string => $this->tableOf($name), self::KEYS)));
        $live = LivemodePrecondition::anyLive(DB::connection(), $tables);

        if ($live !== null) {
            throw new RuntimeException("Refusing to take the world out of the keys: {$live} holds live rows.");
        }

        foreach (self::KEYS as $name) {
            $this->rebuild($name, fn (string $definition): string => str_replace('(tenant_id, livemode, ', '(tenant_id, ', $definition));
        }
    }

    /**
     * @param  Closure(string): string  $reshape  the index definition, old → new
     */
    private function rebuild(string $name, Closure $reshape): void
    {
        $current = $this->definition($name);

        if ($current === null) {
            throw new RuntimeException("No index {$name} to rebuild.");
        }

        $wanted = $reshape($current);

        if ($wanted === $current) {
            return; // already done
        }

        $table = $this->tableOf($name);
        $temporary = substr($name, 0, 50).'_world';

        // A leftover from a run that died mid-build is INVALID and would be
        // skipped by `if not exists`: start it again.
        if ($this->definition($temporary) !== null && ! $this->valid($temporary)) {
            DB::statement("drop index concurrently if exists {$temporary}");
        }

        DB::statement(str_replace(
            ["CREATE UNIQUE INDEX {$name} ON", 'CREATE UNIQUE INDEX'],
            ["CREATE UNIQUE INDEX CONCURRENTLY IF NOT EXISTS {$temporary} ON", 'CREATE UNIQUE INDEX'],
            $wanted,
        ));

        if (! $this->valid($temporary)) {
            throw new RuntimeException("{$temporary} was built INVALID; {$name} is left as it was.");
        }

        if ($this->isConstraint($table, $name)) {
            $this->step(function () use ($table, $name, $temporary): void {
                DB::statement("alter table {$table} drop constraint {$name}");
                DB::statement("alter table {$table} add constraint {$name} unique using index {$temporary}");
            });

            return;
        }

        DB::statement("drop index concurrently if exists {$name}");
        $this->step(fn () => DB::statement("alter index {$temporary} rename to {$name}"));
    }

    private function definition(string $index): ?string
    {
        $row = DB::selectOne('select indexdef from pg_indexes where schemaname = current_schema() and indexname = ?', [$index]);

        return $row === null ? null : (string) $row->indexdef;
    }

    private function valid(string $index): bool
    {
        return (bool) (DB::selectOne(
            'select ix.indisvalid as v from pg_index ix join pg_class i on i.oid = ix.indexrelid where i.relname = ?',
            [$index],
        )->v ?? false);
    }

    private function tableOf(string $index): string
    {
        return (string) DB::selectOne('select tablename from pg_indexes where schemaname = current_schema() and indexname = ?', [$index])->tablename;
    }

    private function isConstraint(string $table, string $name): bool
    {
        return DB::selectOne('select 1 as x from pg_constraint where conrelid = ?::regclass and conname = ?', [$table, $name]) !== null;
    }

    private function step(Closure $work): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                DB::transaction(function () use ($work): void {
                    DB::statement("set local lock_timeout = '2s'");
                    $work();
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

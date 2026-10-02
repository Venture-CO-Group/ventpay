<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The gateway account's own stop/resume history (HUMAN-QUEUE #95 b, e; owner
 * decision of 2026-10-01).
 *
 * Two things need this, and neither is served by `gateway_accounts.new_charges_stopped_at`
 * alone — that column only ever holds the CURRENT stop, and is overwritten the
 * moment the account resumes:
 *
 * - resuming a stopped account has to extend the first-charge window by how
 *   long it was stopped, for the subscription documents that finalised
 *   during the stop and are still uncharged (b);
 * - the dunning entitlement ladder has to exclude stopped time from its day
 *   count, across however many stop/resume cycles happened since a process
 *   started (e).
 *
 * Both read the same history through `GatewayStopOverlap` (Payments\Domain),
 * which merges and sums whatever this table holds — one shared piece of
 * arithmetic, property-tested, rather than two.
 *
 * ONE ROW PER EVENT, never updated: `stopped` and `resumed` are their own
 * rows, paired by `DatabaseGatewayStopHistory` into intervals (an unclosed
 * `stopped` is still in effect). An interval-shaped row whose `resumed_at`
 * gets written in place was considered and set aside — every other
 * append-only table in this schema (`audit_logs`, `dunning_attempts`,
 * `journal_lines`…) grants `insert` only, never `update`, and a table that
 * needs an exception from day one is a worse fit for "history" than two rows
 * are.
 *
 * `seq` is a monotonic sequence, the same answer `fx_rates` and
 * `payment_methods` already use for the same class of problem (PR #101
 * review): `occurred_at` is a `TIMESTAMPTZ` with no guaranteed sub-second
 * resolution, and two events landing in the same instant — a frozen test
 * clock, or two requests racing on the same second — would otherwise tie,
 * and `id` is `Str::uuid()`, random, so ordering by it breaks the tie with
 * nothing. `DatabaseGatewayStopHistory` orders by `(occurred_at, seq)`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create sequence gateway_account_stops_seq_seq as bigint');

        Schema::create('gateway_account_stops', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            // Not `foreignUuid(...)->constrained(...)`: the FK below is
            // composite, `(tenant_id, gateway_account_id)`, the same shape
            // every other tenant-scoped reference in this schema uses — a
            // plain single-column FK here would let a row reference another
            // tenant's account.
            $table->uuid('gateway_account_id');
            $table->bigInteger('seq')->unique();
            $table->string('event', 8);
            $table->timestampTz('occurred_at');
            $table->timestampsTz();

            // Composite, so a row cannot reference across tenants — the same
            // shape every other scoped table here uses.
            $table->unique(['tenant_id', 'id']);
            $table->index(['gateway_account_id', 'occurred_at']);
        });

        DB::statement(
            'alter table gateway_account_stops
             alter column seq set default nextval(\'gateway_account_stops_seq_seq\')'
        );
        DB::statement('alter sequence gateway_account_stops_seq_seq owned by gateway_account_stops.seq');

        // Composite, referencing the account's own `(tenant_id, id)` unique
        // pair — the FK itself is what stops a row naming another tenant's
        // account. NOT cascade (PR #101 review): the account's deletion
        // story is not this table's to decide, and an account that still
        // has history is a reason to look, not to silently lose it. A
        // tenant's own offboarding/GDPR path still works, through the
        // `tenant_id` cascade above — that one DOES cascade, on purpose.
        //
        // `NO ACTION`, not `RESTRICT` (PR #101 review, round 2 SHOULD 1):
        // this row sits in a DIAMOND — a tenant delete cascades to
        // `gateway_accounts` through ITS OWN `tenant_id`, and separately to
        // THIS table through this table's OWN `tenant_id`, and this FK is a
        // THIRD path between the same two tables. `RESTRICT` is checked
        // immediately as each row is processed, before Postgres is
        // guaranteed to have finished the `tenant_id` cascade on
        // `gateway_accounts`, and can raise on an account that the SAME
        // statement is already in the middle of removing. `NO ACTION`
        // checks at the end of the statement, by which time every cascade
        // the statement triggered has already run — so a tenant purge with
        // a stop history on record still goes through in one piece, while a
        // gateway account deleted ALONE, with its tenant surviving, is
        // refused exactly as before.
        DB::statement(
            'alter table gateway_account_stops
             add constraint gateway_account_stops_account_fk
             foreign key (tenant_id, gateway_account_id)
             references gateway_accounts (tenant_id, id)
             on delete no action'
        );

        DB::statement(
            "alter table gateway_account_stops add constraint gateway_account_stops_event_known
             check (event in ('stopped', 'resumed'))"
        );

        $this->backfill();

        TenantPolicy::apply('gateway_account_stops', ['select', 'insert']);

        // The application role inserts these rows, so it needs the sequence
        // (PR #101 review) — the same grant `payment_methods`' own sequence
        // needed, for the same reason: the migration runs as the owner, the
        // application does not.
        DB::statement('grant usage, select on sequence gateway_account_stops_seq_seq to '.$this->appRole());
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_account_stops');
        DB::statement('drop sequence if exists gateway_account_stops_seq_seq');
    }

    /**
     * The backfill, run where row level security cannot hide it (PR #101
     * review, round 2 BLOCKING).
     *
     * `gateway_accounts` is under FORCE ROW LEVEL SECURITY, which binds the
     * owner too, and a migration binds no session tenant: a plain SELECT
     * here would silently see ZERO rows on any deployment whose owner is not
     * a superuser — not an error, not a warning, a backfill that ran and
     * backfilled nothing. Dev and CI never show it (their owner has
     * BYPASSRLS), which is exactly how this shipped the first time. FORCE is
     * lifted for the length of the read and restored in `finally`, the same
     * way `2026_09_28_100000` (usage reference digests), `2026_10_23_100000`
     * (paid amounts) and `2026_11_01_100000` (dispute reasons) already do it.
     *
     * Its own method, not inlined into `up()`: a test that wants to run the
     * REAL toggle-and-restore sequence, rather than a copy of it, needs a
     * name reflection can reach.
     */
    private function backfill(): void
    {
        try {
            DB::statement('alter table gateway_accounts no force row level security');
        } catch (QueryException $exception) {
            throw new RuntimeException(
                'Cannot backfill gateway_account_stops: row level security hides part of gateway_accounts from '
                .'this role, so the read would silently see nothing. Run this migration as the table owner. ('
                .$exception->getMessage().')'
            );
        }

        try {
            $accounts = DB::table('gateway_accounts')
                ->whereNotNull('new_charges_stopped_at')
                ->get(['id', 'tenant_id', 'new_charges_stopped_at']);

            foreach ($accounts as $account) {
                DB::table('gateway_account_stops')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $account->tenant_id,
                    'gateway_account_id' => $account->id,
                    'event' => 'stopped',
                    'occurred_at' => $account->new_charges_stopped_at,
                    'created_at' => $account->new_charges_stopped_at,
                    'updated_at' => $account->new_charges_stopped_at,
                ]);
            }

            // HONEST, not assumed (PR #101 review, round 2 BLOCKING; fixed
            // again in the #96 packet review, NIT): comparing `$inserted` —
            // a count this very loop incremented — against `$accounts->count()`
            // — the count of the very collection this loop iterated — is a
            // tautology. Every `insert()` above would have to THROW for the
            // two to diverge, and a thrown exception already propagates out
            // of this method on its own; the comparison could never catch
            // anything a plain re-raise would not.
            //
            // What actually answers "did the backfill cover every already-
            // stopped account" is an independent read of the TARGET table,
            // against the SAME source condition, under the SAME lifted
            // FORCE, in the SAME transaction: a stopped account with no
            // `stopped` row of its own.
            $missing = (int) DB::selectOne(
                'select count(*) as missing
                 from gateway_accounts a
                 where a.new_charges_stopped_at is not null
                   and not exists (
                       select 1 from gateway_account_stops s
                       where s.gateway_account_id = a.id and s.event = \'stopped\'
                   )'
            )->missing;

            if ($missing !== 0) {
                throw new RuntimeException(
                    "Backfilling gateway_account_stops left {$missing} already-stopped gateway account(s) "
                    .'with no stopped row.'
                );
            }
        } finally {
            DB::statement('alter table gateway_accounts force row level security');
        }
    }

    private function appRole(): string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        return $role;
    }
};

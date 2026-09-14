<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Specifikáció 14.5. What the provider says happened, against what we recorded.
 *
 * The point of the table is the part nobody enjoys: a difference gets a row,
 * and the row stays open until a person explains it. There is no automatic
 * smoothing — a correcting entry written by the thing that found the
 * difference explains nothing and hides everything, and the next month starts
 * from a number that agrees with itself for no reason.
 *
 * A run is one provider, one window, one tenant. It records the totals it
 * compared, not only the differences: a run that found nothing is evidence,
 * and without the totals beside it there is no way to tell that from a run
 * that compared nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliation_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('provider', 32);
            $table->timestampTz('period_start');
            $table->timestampTz('period_end');
            $table->string('state', 20)->default('running');

            // The three figures that were compared, in minor units. Money
            // columns are BIGINT plus a CHAR(3), never a decimal.
            $table->bigInteger('provider_total_minor')->default(0);
            $table->bigInteger('recorded_total_minor')->default(0);
            // What the ledger's 1100 said at the time. Null while the ledger
            // is not authoritative — see the reconciler for why that is
            // reported rather than quietly treated as zero.
            $table->bigInteger('ledger_total_minor')->nullable();
            $table->char('currency', 3);

            $table->unsignedInteger('item_count')->default(0);
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->string('failure_reason', 500)->nullable();
            $table->timestampsTz();

            // One run per provider, window and currency. A second one for the
            // same window is a re-run, and it replaces nothing: the unique is
            // what makes a daily job safe to run twice in a day.
            $table->unique(['tenant_id', 'provider', 'period_start', 'period_end', 'currency'], 'reconciliation_runs_window');
            // The composite a child's foreign key points at: a cross-tenant
            // reference is then impossible to write rather than merely
            // forbidden by a policy.
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'state']);
        });

        DB::statement(
            "alter table reconciliation_runs add constraint reconciliation_runs_state_known
             check (state in ('running', 'completed', 'failed'))"
        );

        DB::statement(
            'alter table reconciliation_runs add constraint reconciliation_runs_window_ordered
             check (period_start < period_end)'
        );

        Schema::create('reconciliation_items', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('reconciliation_run_id');
            $table->string('type', 32);

            // Whichever side knows about it. A missing event has only the
            // provider's reference; an unknown transaction has only ours.
            $table->string('external_reference', 255)->nullable();
            $table->string('internal_reference', 255)->nullable();
            // The provider's own id for the movement, which is what makes one
            // finding distinguishable from another: a charge and each of its
            // partial refunds share a source reference, and keyed on that
            // alone they collapse into one row carrying whichever difference
            // was written last.
            $table->string('provider_reference', 255)->nullable();

            // The difference, as money. Positive means the provider has more
            // than we recorded; the sign is the whole information in an
            // amount_mismatch and losing it makes the row unreadable.
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);

            // 'open' until somebody accounts for it, 'explained' when they
            // have — or 'resolved', when a later run no longer finds the
            // difference at all. Resolved rather than deleted: a difference
            // that went away because the missing webhook finally arrived is
            // itself something worth being able to read back, and a findings
            // table the daily job can empty is a findings table that proves
            // nothing.
            $table->string('state', 20)->default('open');
            // A person's words about why this is not a problem, or what was
            // done about it. Free text, so it has a retention rule like every
            // other free text in this system.
            $table->text('explanation')->nullable();
            $table->string('explained_by', 128)->nullable();
            $table->timestampTz('explained_at')->nullable();
            $table->timestampsTz();

            $table->foreign(['tenant_id', 'reconciliation_run_id'])
                ->references(['tenant_id', 'id'])->on('reconciliation_runs')->cascadeOnDelete();

            $table->index(['tenant_id', 'state']);
            $table->index(['tenant_id', 'reconciliation_run_id']);
        });

        // One row per distinct finding, enforced in the database and not only
        // in the code that writes it: an in-memory map is a guarantee that
        // lasts until the next caller.
        //
        // Over coalesce(), not the columns themselves. Three of the six are
        // nullable, and in PostgreSQL two rows differing only in a NULL do not
        // collide — so a plain unique would let exactly the findings that name
        // one side (every unknown transaction) duplicate freely, which is the
        // case it was written for.
        DB::statement(
            "create unique index reconciliation_items_distinct on reconciliation_items (
                 tenant_id, reconciliation_run_id, type,
                 coalesce(external_reference, ''), coalesce(internal_reference, ''),
                 coalesce(provider_reference, '')
             )"
        );

        DB::statement(
            "alter table reconciliation_items add constraint reconciliation_items_type_known
             check (type in ('missing_event', 'unknown_transaction', 'amount_mismatch', 'fx_difference'))"
        );

        DB::statement(
            "alter table reconciliation_items add constraint reconciliation_items_state_known
             check (state in ('open', 'explained', 'resolved'))"
        );

        // An explained item says who and when. Without this the three columns
        // drift apart and a reader cannot tell an explanation from a blank.
        DB::statement(
            "alter table reconciliation_items add constraint reconciliation_items_explained_consistently
             check (
               (state in ('open', 'resolved') and explanation is null and explained_by is null
                   and explained_at is null)
               or (state = 'explained' and explanation is not null and explained_by is not null
                   and explained_at is not null)
             )"
        );

        // An item names at least one side. A difference that names neither is
        // a row nobody can act on.
        DB::statement(
            'alter table reconciliation_items add constraint reconciliation_items_names_something
             check (external_reference is not null or internal_reference is not null)'
        );

        Schema::create('accounting_periods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->timestampTz('closed_at');
            // The ventSSO subject who closed it. A close is a person's act.
            $table->string('closed_by', 128);
            $table->timestampsTz();

            // Closed once. A second close of the same month is either a
            // mistake or an attempt to re-close after the fact, and neither
            // should be silent.
            $table->unique(['tenant_id', 'year', 'month']);
        });

        DB::statement(
            'alter table accounting_periods add constraint accounting_periods_month_valid
             check (month between 1 and 12)'
        );

        TenantPolicy::apply('reconciliation_runs', ['select', 'insert', 'update']);
        // No update on the items themselves beyond explaining them, which is
        // an update — the type and the amount are what the run found, and a
        // finding that can be edited is not a finding.
        TenantPolicy::apply('reconciliation_items', ['select', 'insert', 'update']);
        // Insert and read only: a closed month does not reopen by UPDATE. If
        // it has to reopen, that is a decision with a name on it, and it will
        // need a migration or an owner-connection command that leaves a trail.
        TenantPolicy::apply('accounting_periods', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliation_runs');
    }
};

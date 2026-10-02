<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gateway_account_stops', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('gateway_account_id')->constrained('gateway_accounts')->cascadeOnDelete();
            $table->string('event', 8);
            $table->timestampTz('occurred_at');
            $table->timestampsTz();

            // Composite, so a row cannot reference across tenants — the same
            // shape every other scoped table here uses.
            $table->unique(['tenant_id', 'id']);
            $table->index(['gateway_account_id', 'occurred_at']);
        });

        DB::statement(
            "alter table gateway_account_stops add constraint gateway_account_stops_event_known
             check (event in ('stopped', 'resumed'))"
        );

        TenantPolicy::apply('gateway_account_stops', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_account_stops');
    }
};

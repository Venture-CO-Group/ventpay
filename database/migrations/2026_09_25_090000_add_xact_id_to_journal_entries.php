<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The writing transaction's id, so a paged export cannot skip an entry.
 *
 * `sequence` is handed out by `nextval` when the INSERT runs, but a row only
 * becomes visible when its transaction COMMITS — and those two orders are not
 * the same. A slower transaction takes a lower sequence and appears later. A
 * reader paging by sequence can therefore pass the point where that entry
 * belongs before the entry is there, and then never return it: measured, with
 * two connections, an entry that no page ever yielded.
 *
 * In a ledger export a skipped entry is missing money, and nothing about the
 * response says anything went wrong. So the export only pages rows whose
 * writing transaction is no longer in flight — `xact_id` below the oldest
 * running transaction — which is a set that cannot grow behind the reader.
 *
 * Nullable, and null means "written before this column existed": those entries
 * are long committed, so they are always safe to page. Expand-only, no
 * backfill, nothing rewritten — `journal_entries` has no UPDATE grant and this
 * migration does not need one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            // xid8 is 64-bit and does not wrap, which is the whole reason for
            // storing it rather than reading the row's own 32-bit `xmin`:
            // comparing xmin across a wraparound gives the wrong answer exactly
            // once, silently, on a busy database.
            $table->bigInteger('xact_id')->nullable();
        });

        Schema::table('journal_entries', function (Blueprint $table): void {
            // The export's own index: the paging predicate is
            // (tenant, sequence) with an xact_id bound, and without this it
            // scans the global sequence index and filters other tenants' rows.
            $table->index(['tenant_id', 'sequence'], 'journal_entries_tenant_sequence');

            // And one for the completeness check, which asks whether anything
            // in the window is still being withheld. In the ordinary case —
            // nothing is — the answer is a proof of absence, and without an
            // index that means reading the tenant's whole window, once per
            // page, on the database the payment path uses.
            $table->index(['tenant_id', 'xact_id'], 'journal_entries_tenant_xact');
        });
    }

    public function down(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropIndex('journal_entries_tenant_xact');
            $table->dropIndex('journal_entries_tenant_sequence');
            $table->dropColumn('xact_id');
        });
    }
};

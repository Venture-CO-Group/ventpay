<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Where an entry came from, and what it was converted at (specifikáció 14.3).
 *
 * Two additions, and both exist because an entry has to be answerable a year
 * later.
 *
 * `source_event_id` is the domain event that caused it, and the unique index on
 * it is what makes posting idempotent. The outbox relay publishes at least
 * once — a listener that threw after writing, a worker killed between the write
 * and the acknowledgement — and the fifth prohibition means a double posting
 * cannot be deleted afterwards. It has to be impossible to write twice, and
 * the only place that can be true is the database.
 *
 * `fx_rate_id` is the quotation the forint column was computed at. The money
 * rules require every conversion to record it; without it the forint figures
 * are numbers somebody produced once, and "why is this 49 530" has no answer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->uuid('source_event_id')->nullable();
            $table->uuid('fx_rate_id')->nullable();
            // The day whose quotation applied, which is not always the day the
            // entry was posted: a weekend or a holiday means the newest
            // quotation is older, and the difference is the question somebody
            // asks about a year-end figure.
            $table->date('fx_quote_date')->nullable();
        });

        // One entry per event. A manual or reversing entry has no source, and
        // several of those are ordinary — hence the partial index.
        DB::statement(
            'create unique index journal_entries_one_per_source_event on journal_entries
             (tenant_id, source_event_id) where source_event_id is not null'
        );

        // A forint figure THIS SYSTEM computed has to say what it was
        // computed at. Scoped to entries posted from an event, because that is
        // where the ledger does the conversion itself — an entry handed to
        // `post()` arrives with its forint column already filled in by a
        // caller who did their own conversion, and demanding a quotation id
        // from them would only produce a made-up one.
        DB::statement(
            'alter table journal_entries add constraint journal_entries_fx_cited
             check (currency = \'HUF\' or source_event_id is null or fx_rate_id is not null)'
        );
    }

    public function down(): void
    {
        DB::statement('alter table journal_entries drop constraint if exists journal_entries_fx_cited');
        DB::statement('drop index if exists journal_entries_one_per_source_event');

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropColumn(['source_event_id', 'fx_rate_id', 'fx_quote_date']);
        });
    }
};

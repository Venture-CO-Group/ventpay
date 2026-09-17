<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A transaction id is never negative, and the export relies on it.
 *
 * `DatabaseJournal` compares against `coalesce(pg_current_xact_id_if_assigned(),
 * -1)` — the sentinel works because no row can carry −1. That was a property
 * of PostgreSQL rather than of this schema, which is to say it was a
 * supposition. One line makes it a rule, and the day somebody backfills the
 * column from somewhere else, the database refuses instead of the export
 * quietly matching the wrong rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'alter table journal_entries add constraint journal_entries_xact_id_positive
             check (xact_id is null or xact_id > 0)'
        );
    }

    public function down(): void
    {
        DB::statement('alter table journal_entries drop constraint journal_entries_xact_id_positive');
    }
};

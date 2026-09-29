<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #96 (g), a #88 review NIT-je: a `fiscal_documents.reopened_at`
 * cheap CHECK.
 *
 * `reopened_at` is written by exactly one place, `DatabaseFiscalIssuance::
 * reopen()`, and the column's whole purpose (see the docblock on the
 * migration that added it, `2026_10_29_100000_…`) is to say WHEN A PERSON
 * LAST REOPENED a row that already existed — so it can never sit before the
 * row's own `created_at`. Nothing in the application enforces that today; the
 * constraint means a stray backfill, a clock skew or a copy-pasted timestamp
 * fails loudly at the database rather than quietly shifting a document's
 * measured age in `DatabaseFiscalHealth`'s stuck-alarm.
 *
 * NOT VALID, then VALIDATE, as the repo's other late CHECKs on an existing
 * table do (`billing_documents_written_off_consistently`): every existing row
 * has `reopened_at is null` — the column did not exist before yesterday's
 * migration, so nothing to backfill.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'alter table fiscal_documents add constraint fiscal_documents_reopened_after_created
             check (reopened_at is null or reopened_at >= created_at) not valid'
        );

        DB::statement('alter table fiscal_documents validate constraint fiscal_documents_reopened_after_created');
    }

    public function down(): void
    {
        DB::statement('alter table fiscal_documents drop constraint fiscal_documents_reopened_after_created');
    }
};

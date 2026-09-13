<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A voided period can be billed again (owner decision, 2026-09-13).
 *
 * Until now "one document per subscription per period" was absolute, and the
 * billing frontier could only move forward. Together they meant that a
 * document issued with the wrong amount could be voided and then never
 * replaced: that month was unbillable for ever. Which is a thing you discover
 * on the first operational mistake, and cannot fix afterwards.
 *
 * The uniqueness becomes partial — one *live* document per period. A voided
 * one is a record of something that was withdrawn, not a claim on the month,
 * and the month can be billed again.
 *
 * What this deliberately does not do is make the nightly run re-raise it. The
 * run only ever looks at the period a subscription is in, and by the time
 * anybody voids a document that period has usually rolled — so a retreating
 * frontier would have no consumer, and a mechanism with no consumer is a
 * mechanism nobody tests. Composing the replacement is a deliberate act by a
 * person, which means the admin surface in M5; BACKLOG carries it. This is
 * the half that has to exist first, because it is the half that cannot be
 * added later: a month made permanently unbillable by a unique index stays
 * that way.
 *
 * `down()` restores the total uniqueness, and that is not always possible
 * with data: once a voided document and its replacement exist for the same
 * period_start, the old constraint cannot be recreated. Stated rather than
 * discovered during a rollback.
 *
 * One guarantee moves house with this change. While the uniqueness was total,
 * the database was the last line against billing a period twice; now that it
 * only covers live documents, the last line is `billed_through`, which the
 * application writes without a condition. The frontier guard in the run
 * reaches it first, so there is no path today — but the guarantee is in PHP
 * now, not in SQL, and BACKLOG names the exclusion constraint that would
 * bring it back for M5.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table billing_documents drop constraint billing_documents_one_per_period');

        DB::statement(
            "create unique index billing_documents_one_live_per_period
             on billing_documents (subscription_id, period_start)
             where status <> 'void'"
        );

    }

    public function down(): void
    {
        DB::statement('drop index if exists billing_documents_one_live_per_period');

        DB::statement(
            'alter table billing_documents
             add constraint billing_documents_one_per_period unique (subscription_id, period_start)'
        );

    }
};

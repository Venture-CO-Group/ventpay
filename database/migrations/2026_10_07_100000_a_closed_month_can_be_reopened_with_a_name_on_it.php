<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The way out of a close — HUMAN-QUEUE #33, owner decision of 2026-09-19.
 *
 * Closing was one-way, and deliberately: the application role has neither
 * `update` nor `delete` on `accounting_periods`, so a month closed by a
 * mistyped command or a misread report stayed closed for good, and every
 * later month's reconciliation rested on an endpoint that was never true.
 * The discipline was right; having no exit was not.
 *
 * WHAT THE OWNER GRANTED, and what they did not. Not an editable close: the
 * close row STAYS — not deleted, not overwritten — and the reopening writes
 * its own reason and its own name beside it. A reader of the books sees that
 * the month was closed, and then that somebody, for a stated reason, opened
 * it again. A reopening only a `psql` history knows about is the same defect
 * as a close that an UPDATE can undo: the absence of a trace.
 *
 * AND THE APPLICATION ROLE'S PRIVILEGES DO NOT MOVE. This migration adds
 * columns and constraints and grants nothing: `accounting_periods` stays
 * `select` and `insert` for the application role, exactly as the decision
 * says. The reopening runs on the OWNER connection, from a command.
 *
 * The first version of this migration did the other thing — a column-level
 * `grant update` on the three reopening columns — with a real argument behind
 * it: it keeps the write under row level security and in the same transaction
 * as the audit line. The second reviewer stopped it, and rightly: it widens a
 * live database role's privileges against a written owner decision, and no
 * reviewer and no engineering argument decides that. The owner was asked, and
 * chose what they had already written (2026-09-21).
 *
 * AND THE UNIQUE INDEX BECOMES PARTIAL. A reopened month has to be closable
 * again, and closing inserts. Scoped to the rows that still stand
 * (`reopened_at is null`), the index goes on saying the thing worth saying —
 * a month is closed at most once at a time — while the history of closes and
 * reopenings accumulates underneath it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->timestampTz('reopened_at')->nullable();
            // The name the operator stated. Not an authenticated identity —
            // a console command has no signed-in member, and this column is
            // worth exactly as much as control of the shell that ran it. The
            // close's own `closed_by` carries the same caveat.
            $table->string('reopened_by', 128)->nullable();
            // Why. Free text, and required by the service rather than by the
            // column, because a column cannot tell a reason from a full stop.
            $table->text('reopen_reason')->nullable();
        });

        DB::statement(
            'alter table accounting_periods add constraint accounting_periods_reopened_consistently
             check (
               (reopened_at is null and reopened_by is null and reopen_reason is null)
               or (reopened_at is not null and reopened_by is not null and reopen_reason is not null)
             )'
        );

        // The three columns move together or not at all, so a half-written
        // reopening cannot leave a month that is neither open nor closed.

        // And the reopening cannot predate the close it undoes. The moment is
        // load-bearing — it is what says when the month became writable again
        // — and one set before `closed_at`, or years ahead, would make the
        // trail say something that did not happen while `isClosed()`, which
        // only looks for null, answers "open" regardless.
        DB::statement(
            'alter table accounting_periods add constraint accounting_periods_reopened_after_closing
             check (reopened_at is null or reopened_at >= closed_at)'
        );

        DB::statement('alter table accounting_periods drop constraint accounting_periods_tenant_id_year_month_unique');

        DB::statement(
            'create unique index accounting_periods_one_standing_close
             on accounting_periods (tenant_id, year, month) where reopened_at is null'
        );

        // Once. A reopening that already happened does not happen again, and
        // its moment does not move.
        //
        // The trigger fires for EVERY role, the owner included — which is the
        // point, because the owner connection is the one that performs a
        // reopening. A future migration that needs to backfill one of these
        // columns on a reopened row will have to disable it deliberately, and
        // that is the right amount of friction for a write that rewrites when
        // a month became writable.
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_accounting_period_reopened_once()
            returns trigger
            language plpgsql
            as $$
            begin
                if old.reopened_at is not null then
                    raise exception
                        'Accounting period %-% has already been reopened.', old.year, old.month
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;

            create trigger accounting_period_reopened_once
            before update on accounting_periods
            for each row
            execute function ventpay_accounting_period_reopened_once();
        SQL);
    }

    /**
     * DESTRUCTIVE, and it has to be said rather than discovered.
     *
     * Dropping the three columns destroys every record of every reopening —
     * that much is unavoidable in any `down()` for this change. What is not
     * obvious is the second half: the partial index allows two rows for one
     * month (a superseded close and a standing one), and the full unique
     * constraint this restores cannot hold them. So the superseded rows go
     * too, and on a database where a month was reopened and closed again that
     * is a close being deleted, not just a column.
     *
     * The first version of this method did not do it, and `migrate:rollback`
     * simply failed on any such database with a duplicate-key error — which is
     * a worse answer, because a `down()` that cannot run is not a way back.
     */
    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists accounting_period_reopened_once on accounting_periods;
            drop function if exists ventpay_accounting_period_reopened_once();
        SQL);

        // AND THE POLICY HAS TO BE LIFTED FOR IT. `force row level security`
        // binds the table's OWNER too, and a migration runs on the owner
        // connection where nothing sets the tenant variable — so this DELETE
        // matches no rows and reports success, and the unique constraint
        // below then fails on the duplicates it was supposed to remove.
        //
        // Invisible in development, because the owner role there is a
        // superuser and superusers bypass row level security entirely. That
        // is the second time in this one packet that a write on the owner
        // connection was silently correct only because of a development
        // privilege; the first was the reopening's own tenant scoping. The
        // second reviewer measured both.
        //
        // `no force` is the table owner's right without being a superuser,
        // and it lifts exactly the owner's own exemption for these two
        // statements.
        DB::statement('alter table accounting_periods no force row level security');

        DB::statement('delete from accounting_periods where reopened_at is not null');

        DB::statement('alter table accounting_periods force row level security');

        DB::statement('drop index accounting_periods_one_standing_close');

        DB::statement('alter table accounting_periods drop constraint accounting_periods_reopened_after_closing');
        DB::statement('alter table accounting_periods drop constraint accounting_periods_reopened_consistently');

        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->dropColumn(['reopened_at', 'reopened_by', 'reopen_reason']);
            $table->unique(['tenant_id', 'year', 'month']);
        });
    }
};

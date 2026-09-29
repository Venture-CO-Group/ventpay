<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per mail ventMail should send, written by whichever module calls
 * `Mailer::send()`.
 *
 * The queue carries only this row's id (`SendVentMailMessage`, and
 * `tests/Contract/QueuedJobConstructorsAreScalarTest.php` is why a job
 * constructor may hold nothing else): the `MailMessage` a caller builds
 * carries an open `data` array, and a job typed for one would be a second,
 * Redis-resident copy of whatever is in it, ageing past whatever this row's
 * own retention already decided.
 *
 * The row's own id doubles as the `Idempotency-Key` ventMail is sent — a job
 * that runs twice for the same row asks ventMail to do the same thing twice,
 * not two different things, and ventMail's own dedup collapses that into one
 * delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_dispatches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('to');
            $table->string('subject');
            $table->string('template');
            $table->jsonb('data');
            // An opaque correlation key the CALLER writes and Platform never
            // reads — 'customer:<id>' for Dunning today. `to` moves (a
            // customer changes their billing e-mail) and this does not, so
            // an erasure request can find every row that was ever about a
            // subject without re-deriving what address it went to at the
            // time. Nullable: a caller with no subject to name one by has
            // nothing to lose — the address-matching fallback still applies.
            $table->string('subject_ref')->nullable();
            // The caller's own notion of "the same notification again", when
            // it has one — today's one caller passes none. Nullable, and left
            // out of the unique index's unhappy path on purpose: Postgres
            // treats every null as distinct, so rows with none never collide.
            $table->string('idempotency_key')->nullable();
            $table->string('status')->default('pending');
            $table->smallInteger('attempts')->default(0);
            // The class and ventMail's own error code, never a message — the
            // same reduction SafeReason applies everywhere else a failure is
            // stored, because a message can carry a bound value.
            $table->text('last_error')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'subject_ref']);
        });

        TenantPolicy::apply('mail_dispatches', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        Schema::dropIfExists('mail_dispatches');
    }
};

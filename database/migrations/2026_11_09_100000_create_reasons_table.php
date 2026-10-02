<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The shared home for a free-text reason an administrator typed (HUMAN-QUEUE
 * #72, #95 c; owner decision, 2026-10-01).
 *
 * `audit_logs` is append-only and kept for years, sometimes hash-chained —
 * exactly the wrong place for something a person wrote in their own words,
 * which can carry a customer's name the same way `reopen_reason` on
 * `accounting_periods` already does (`config/ventpay.php`'s own note on that
 * column is the reason it is NOT the model here: that reason is a fiscal
 * record on purpose and keeps the eight years `audit_logs` does — these are
 * not). The dunning override's reason, a gateway account's stop/resume
 * reason, an invoicer account's activation reason, and anything like them
 * are an operator's judgement call, not part of the fiscal record, so they
 * get a shorter, prunable life of their own: `audit_logs.changes` keeps only
 * a `reason_ref`, this row's id, and never the text.
 *
 * ONE SHARED TABLE rather than a column grown on each subject's own table
 * (the way `integration_setups.abandon_reason` already does it, which this
 * does NOT replace — that row has its own retention and this migration
 * leaves it alone): `dunning_processes` is one row that reschedules many
 * times, a gateway account's stop/resume is already an append-only EVENT
 * table with nothing of its own to say about a reason's retention, and an
 * invoicer account's activation has no event table at all. A single shape —
 * who the reason is about (`subject_type`, `subject_id`), what write it
 * belongs to (`action`, matching the audit row's own `action` so the two can
 * be read side by side), the text, and when it was written — covers all of
 * them, and the next admin write that needs the same shape asks for nothing
 * new.
 *
 * APPEND-ONLY BY GRANT, the same as `audit_logs`: the application role may
 * `select` and `insert`, never `update` or `delete`. Pruning past
 * `ventpay.retention.reason_days` (730, matching the integration abandon
 * reason and the subscription change note) is `ventpay:prune-kernel`'s job,
 * on the owner connection — a full DELETE, not a cleared column: unlike
 * `integration_setups` or `subscription_events`, a `reasons` row carries
 * nothing else worth keeping once its text is gone. No foreign key ties
 * `subject_id` to the table it names — `subject_type` varies, and the only
 * thing that ever looks this row up again is the `reason_ref` an audit entry
 * holds in its own JSON, never a join.
 *
 * NO FOREIGN KEY FROM `audit_logs` to this table either, and deliberately:
 * `audit_logs.changes` is a JSONB blob, and a reason row is pruned on ITS OWN
 * schedule, independent of the audit row that references it — an audit entry
 * outliving the reason it names is the expected end state, not a broken
 * reference. `Reasons::find()` answers null once that happens, and the
 * screen that reads it shows "reason deleted".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reasons', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('subject_type', 64);
            $table->uuid('subject_id');
            $table->string('action', 80);
            $table->string('text', 500);
            $table->timestampTz('created_at');

            $table->index(['tenant_id', 'subject_type', 'subject_id']);
            $table->index(['tenant_id', 'created_at']);
        });

        TenantPolicy::apply('reasons', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('reasons');
    }
};

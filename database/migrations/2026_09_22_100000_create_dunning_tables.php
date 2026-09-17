<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dunning: the record of asking again, and of stopping (specifikáció 15).
 *
 * One process per billing document, enforced by a unique index. Two would mean
 * two schedules charging the same card for the same invoice, which the
 * customer experiences as being billed twice and the issuer experiences as
 * something worth blocking.
 *
 * The attempts table is append-only by grant, like the fiscal one and for the
 * same reason: when a customer says "you charged me four times in two days",
 * the answer has to be a record that could not have been tidied up afterwards.
 *
 * `state` and the closing columns are held to each other by checks. A process
 * that says it ended without saying when or why is the row somebody finds a
 * year later and cannot explain — and an open process with no next attempt is
 * a customer nobody will ever ask again, which is the failure this whole
 * module exists to make impossible.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dunning_processes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('billing_document_id');
            $table->uuid('subscription_id')->nullable();
            $table->uuid('customer_id');
            $table->string('state', 20);
            // How many times the PROVIDER has answered. Not the number of
            // attempt rows: a skipped attempt (no card on file) and a deferred
            // one (our side broke) both leave a record and neither of them is
            // one of the customer's chances.
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('started_at');
            // When the next attempt is due. Null means nobody is waiting for
            // one — either the process has ended, or it is waiting on the
            // customer.
            $table->timestampTz('next_attempt_at')->nullable();
            $table->string('last_failure_code', 40)->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->string('ended_reason', 40)->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'state']);
            $table->index(['tenant_id', 'next_attempt_at']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table dunning_processes add constraint dunning_processes_document_same_tenant
             foreign key (tenant_id, billing_document_id) references billing_documents (tenant_id, id)
             on delete restrict'
        );
        DB::statement(
            'alter table dunning_processes add constraint dunning_processes_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id)
             on delete restrict'
        );
        // One process per document. Two schedules against one invoice is two
        // charges the customer did not agree to.
        DB::statement(
            'create unique index dunning_processes_one_per_document on dunning_processes
             (tenant_id, billing_document_id)'
        );
        DB::statement(
            "alter table dunning_processes add constraint dunning_processes_state_allowed
             check (state in ('active', 'awaiting_customer', 'recovered', 'exhausted', 'stopped'))"
        );
        // Ended means ended: a state that closes the process carries the moment
        // and the reason, and an open one carries neither.
        DB::statement(
            "alter table dunning_processes add constraint dunning_processes_ending_is_recorded
             check (
                (state in ('active', 'awaiting_customer') and ended_at is null and ended_reason is null)
                or (state in ('recovered', 'exhausted', 'stopped') and ended_at is not null and ended_reason is not null)
             )"
        );
        // An active process has a next attempt; anything else does not. This is
        // the constraint that makes "forgotten in the middle of a schedule"
        // unrepresentable.
        DB::statement(
            "alter table dunning_processes add constraint dunning_processes_active_has_next_attempt
             check ((state = 'active') = (next_attempt_at is not null))"
        );

        Schema::create('dunning_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('dunning_process_id');
            $table->unsignedSmallInteger('attempt');
            $table->timestampTz('scheduled_for');
            $table->timestampTz('attempted_at');
            $table->string('outcome', 20);
            $table->string('failure_code', 40)->nullable();
            // Which payment this attempt produced, when it produced one. Null
            // when the attempt could not even be made.
            $table->uuid('payment_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'dunning_process_id']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table dunning_attempts add constraint dunning_attempts_process_same_tenant
             foreign key (tenant_id, dunning_process_id) references dunning_processes (tenant_id, id)
             on delete restrict'
        );
        DB::statement(
            'create unique index dunning_attempts_one_per_number on dunning_attempts
             (tenant_id, dunning_process_id, attempt)'
        );
        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_outcome_allowed
             check (outcome in ('succeeded', 'failed', 'skipped', 'deferred'))"
        );
        DB::statement(
            "alter table dunning_attempts add constraint dunning_attempts_failure_belongs_to_failure
             check ((outcome = 'failed') or failure_code is null)"
        );

        TenantPolicy::apply('dunning_processes', ['select', 'insert', 'update']);
        // Append-only: an attempt that was made cannot become an attempt that
        // was not.
        TenantPolicy::apply('dunning_attempts', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('dunning_attempts');
        Schema::dropIfExists('dunning_processes');
    }
};

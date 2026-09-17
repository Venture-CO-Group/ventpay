<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a customer was entitled to, and when it changed (specifikáció 15.3).
 *
 * Versioned and kept, because the question that arrives later is never "what
 * can they do now" — the API answers that. It is "what could they do on the
 * fourteenth, when they say the export was blocked". Without a history that
 * question has no answer, and support ends up reconstructing it from invoices.
 *
 * It is an OBSERVATION log, and the difference matters to whoever reads it
 * later. A row is written when somebody asks, so `created_at` is the moment
 * the change was first SEEN, not the moment it happened — a cancellation at
 * nine that nobody queries until two is recorded at two. Support reading this
 * table must not infer "they still had access at noon" from the previous row;
 * the moment a state actually changed lives in `subscription_events`. A
 * customer nobody asks about has no rows at all, which is also true and also
 * worth knowing.
 *
 * A row per CHANGE, not per read. The etag is what decides: identical
 * entitlement, no row, no event. Writing on every read would bury the twelve
 * real changes a year under millions of identical lines, and the history would
 * stop being readable exactly when somebody needs it.
 *
 * Append-only by grant, like the fiscal and dunning attempts: a record of what
 * somebody was allowed to do is worth nothing if it can be tidied up
 * afterwards.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entitlement_snapshots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('customer_id');
            $table->unsignedInteger('version');
            $table->string('plan_key', 120)->nullable();
            $table->string('status', 30);
            $table->string('access', 20);
            // The features as granted at that moment. JSON because the shape is
            // the tenant's catalogue, not ours — a column per feature would
            // make every new feature a migration.
            $table->jsonb('features');
            $table->timestampTz('valid_until')->nullable();
            $table->char('etag', 64);
            $table->timestampsTz();

            $table->index(['tenant_id', 'customer_id', 'version']);
            $table->unique(['tenant_id', 'id']);
        });

        DB::statement(
            'alter table entitlement_snapshots add constraint entitlement_snapshots_customer_same_tenant
             foreign key (tenant_id, customer_id) references customers (tenant_id, id) on delete cascade'
        );
        // One row per version per customer. The version is what a later
        // question is answered by, and two rows claiming to be version 3 make
        // the history unreadable.
        DB::statement(
            'create unique index entitlement_snapshots_one_per_version on entitlement_snapshots
             (tenant_id, customer_id, version)'
        );
        DB::statement(
            "alter table entitlement_snapshots add constraint entitlement_snapshots_access_allowed
             check (access in ('full', 'read_only', 'revoked'))"
        );
        // A revoked entitlement carries no features. Keeping them would leave a
        // row that reads like an entitlement to something.
        DB::statement(
            "alter table entitlement_snapshots add constraint entitlement_snapshots_revoked_has_no_features
             check (access <> 'revoked' or features = '{}'::jsonb)"
        );

        TenantPolicy::apply('entitlement_snapshots', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('entitlement_snapshots');
    }
};

<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Telling the family applications what happened (specifikáció 19).
 *
 * Every consumer app learns about a subscription, an entitlement or a payment
 * from here. The outbox already records what happened and the relay already
 * hands it to in-process listeners; this is the part that leaves the building.
 *
 * NO SECRET IS STORED. The signing key of an endpoint is derived from one
 * platform secret in the environment and the endpoint's own id, so the
 * database holds a version number and nothing else worth stealing — and a
 * database dump, which is the realistic way these leak, carries no signing
 * keys at all. Rotation is a version bump per endpoint rather than a new
 * column of secrets to protect.
 *
 * `webhook_deliveries` is append-only for its facts and mutable only in the
 * columns an attempt moves: an attempt log that can be tidied up afterwards
 * answers no question anybody asks it. The unique index on
 * `(tenant_id, endpoint_id, event_id)` is what makes a redelivery one row with
 * more attempts rather than two rows racing each other — the same shape as the
 * consumption key, and for the same reason: the relay is at-least-once, and
 * everything that retries eventually retries at the same time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_endpoints', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('url', 500);
            $table->string('description', 190)->nullable();
            // Which events this endpoint wants. A list rather than a child
            // table because it is read on every event and written by hand
            // twice a year, and because "subscribed to nothing" has to be
            // expressible — an empty array says it, a missing child row does
            // not.
            $table->jsonb('event_names');
            // The signing key's generation. Bumping it invalidates the old
            // key for this endpoint alone, without touching anybody else's.
            $table->unsignedSmallInteger('secret_version')->default(1);
            $table->boolean('active')->default(true);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'active']);
        });

        DB::statement(
            "alter table webhook_endpoints add constraint webhook_endpoints_url_is_https
             check (url like 'https://%')"
        );

        DB::statement(
            'alter table webhook_endpoints add constraint webhook_endpoints_events_is_array
             check (jsonb_typeof(event_names) = \'array\')'
        );

        TenantPolicy::apply('webhook_endpoints', ['select', 'insert', 'update', 'delete']);

        Schema::create('webhook_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('endpoint_id');
            // The outbox event this carries. Part of the unique key, so the
            // same event reaching the relay twice adds attempts to one
            // delivery instead of sending the consumer two copies.
            $table->uuid('event_id');
            $table->string('event_name', 120);
            $table->jsonb('payload');

            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('delivered_at')->nullable();
            $table->timestampTz('dead_lettered_at')->nullable();

            // What the consumer said. Truncated on the way in: a response body
            // is somebody else's payload, and storing it whole is how an
            // unrelated system's personal data ends up in our tables.
            $table->unsignedSmallInteger('response_status')->nullable();
            $table->string('response_snippet', 500)->nullable();
            $table->string('failure', 190)->nullable();

            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'endpoint_id', 'event_id'], 'webhook_deliveries_one_per_event');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'endpoint_id'])
                ->references(['tenant_id', 'id'])
                ->on('webhook_endpoints')
                ->cascadeOnDelete();
            $table->index(['tenant_id', 'status', 'next_attempt_at'], 'webhook_deliveries_due');
        });

        DB::statement(
            "alter table webhook_deliveries add constraint webhook_deliveries_known_status
             check (status in ('pending', 'delivered', 'dead_lettered'))"
        );

        // A delivered delivery has a moment; a dead lettered one has its own.
        // Without this a row could claim both, or claim neither and still say
        // it was done.
        DB::statement(
            "alter table webhook_deliveries add constraint webhook_deliveries_status_matches_moments
             check (
                (status = 'pending' and delivered_at is null and dead_lettered_at is null)
                or (status = 'delivered' and delivered_at is not null and dead_lettered_at is null)
                or (status = 'dead_lettered' and dead_lettered_at is not null and delivered_at is null)
             )"
        );

        TenantPolicy::apply('webhook_deliveries', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};

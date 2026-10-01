<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The self-service integration wizard's own record (ADR 0003 §2).
 *
 * `integration_setups` is the state machine itself — one row per attempt to
 * wire a family application into a tenant, `draft` through `completed` or
 * `abandoned`. `version` is optimistic concurrency: every transition checks
 * and bumps it, so two tabs open on the same setup conflict loudly (409)
 * rather than racing each other silently.
 *
 * NO SECRET LIVES HERE. `signing_key_version` and `signing_key_revealed_at`
 * record THAT the key was read and which version it was — never the key
 * itself, which `webhook_endpoints`/`EndpointSecret` already never stores
 * either.
 *
 * `abandon_reason` is the one piece of free text this table carries
 * (HUMAN-QUEUE #72): kept here, where it is deleted with the setup's own
 * retention, rather than in the audit trail, which is append-only and never
 * deleted. `audit_logs.changes` records a REFERENCE to this row, never the
 * text itself.
 *
 * `integration_probes` is `WebhookProbe`'s own record of the wizard's
 * try-it-now button (ADR 0003 §2 step 7) — append-only by grant, the same
 * shape `audit_logs` and `gateway_events` are: a probe result is evidence
 * for "did the consumer verify a signature", and a table that could be tidied
 * up afterwards answers nothing. NO RESPONSE BODY: `status_code`,
 * `latency_ms` and `error_code` are everything this module keeps about what
 * the consumer's endpoint answered — the same restraint `HttpWebhookProbe`'s
 * own `logFailure()` already applies to its log line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_setups', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('state', 20);
            $table->unsignedInteger('version')->default(1);
            $table->string('app_name', 255)->nullable();
            $table->string('customer_ref_prefix', 50)->nullable();
            $table->jsonb('scopes')->nullable();
            $table->jsonb('plan_allow_list')->nullable();
            // The `client_id` SLUG, not `service_clients.id`: that is all
            // `ServiceClientRef` exposes across the module boundary —
            // Identity never hands its own internal row id out — and
            // `service_clients` already carries `unique(tenant_id,
            // client_id)` for exactly this (`DatabaseServiceClients`).
            $table->string('service_client_id', 191)->nullable();
            $table->uuid('webhook_endpoint_id')->nullable();
            $table->jsonb('event_names')->nullable();
            $table->unsignedSmallInteger('signing_key_version')->nullable();
            $table->timestampTz('signing_key_revealed_at')->nullable();
            $table->string('probe_outcome', 30)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('abandoned_at')->nullable();
            // Free text (HUMAN-QUEUE #72) — deletable with this row, never
            // copied into the append-only audit trail.
            $table->text('abandon_reason')->nullable();
            // Free text too, the same reason `ServiceClients::register()`'s
            // own `$actor` is: "who asked", alongside the bound audit actor.
            $table->string('created_by', 191)->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'state']);
        });

        DB::statement(
            "alter table integration_setups add constraint integration_setups_state_allowed
             check (state in (
                'draft', 'named', 'scoped', 'client_registered', 'endpoint_registered',
                'key_revealed', 'tested', 'awaiting_ventsso', 'completed', 'abandoned'
             ))"
        );
        DB::statement(
            "alter table integration_setups add constraint integration_setups_probe_outcome_allowed
             check (probe_outcome is null or probe_outcome in ('passed', 'signature_unverified', 'failed'))"
        );
        // The app-prefix slug, the same shape `service_clients` and
        // `webhook_endpoints` already enforce for the identical idea — `$`,
        // not `\z`: Postgres's own `~` operator has no multiline behaviour to
        // opt out of, unlike PCRE, so `$` here matches only the true end of
        // the string (mirrors `service_clients_customer_ref_prefix_is_a_slug`).
        DB::statement(
            "alter table integration_setups add constraint integration_setups_customer_ref_prefix_is_a_slug
             check (customer_ref_prefix is null or customer_ref_prefix ~ '^[a-z][a-z0-9-]*$')"
        );
        // Ended means ended, the same rule `dunning_processes` carries: a
        // closed setup names the moment, and an open one names neither.
        DB::statement(
            "alter table integration_setups add constraint integration_setups_completion_is_recorded
             check ((state = 'completed') = (completed_at is not null))"
        );
        DB::statement(
            "alter table integration_setups add constraint integration_setups_abandonment_is_recorded
             check ((state = 'abandoned') = (abandoned_at is not null and abandon_reason is not null))"
        );
        // Two IN-FLIGHT setups of one tenant cannot claim the same prefix —
        // an abandoned one releases it. A completed setup still holds it:
        // the prefix is now a live service client's, and a second setup
        // reusing it would be naming somebody else's app.
        DB::statement(
            'create unique index integration_setups_tenant_prefix_unique on integration_setups
             (tenant_id, customer_ref_prefix) where abandoned_at is null'
        );
        DB::statement(
            'alter table integration_setups add constraint integration_setups_client_same_tenant
             foreign key (tenant_id, service_client_id) references service_clients (tenant_id, client_id)
             on delete restrict'
        );
        DB::statement(
            'alter table integration_setups add constraint integration_setups_endpoint_same_tenant
             foreign key (tenant_id, webhook_endpoint_id) references webhook_endpoints (tenant_id, id)
             on delete restrict'
        );

        TenantPolicy::apply('integration_setups', ['select', 'insert', 'update']);

        Schema::create('integration_probes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('setup_id');
            $table->string('outcome', 30);
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->timestampTz('created_at');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['tenant_id', 'setup_id']);
        });

        DB::statement(
            "alter table integration_probes add constraint integration_probes_outcome_allowed
             check (outcome in ('passed', 'signature_unverified', 'failed'))"
        );
        DB::statement(
            'alter table integration_probes add constraint integration_probes_setup_same_tenant
             foreign key (tenant_id, setup_id) references integration_setups (tenant_id, id)
             on delete restrict'
        );

        // Append-only: a probe result that happened cannot become one that
        // did not — the same grant shape `audit_logs` carries.
        TenantPolicy::apply('integration_probes', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_probes');
        Schema::dropIfExists('integration_setups');
    }
};

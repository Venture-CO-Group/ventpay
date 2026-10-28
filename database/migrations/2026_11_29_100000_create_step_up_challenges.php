<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The step-up challenges (ADR 0005, HUMAN-QUEUE #125; owner decision D8 of
 * 2026-10-28): one row per request that needed a fresh ventSSO second factor.
 *
 * A challenge is bound to ONE request — tenant, world, person, operation,
 * Idempotency-Key, body hash — and lives through `pending` (opened, the
 * person is at ventSSO) → `satisfied` (a verified ID token said: this person,
 * just now, with a second factor) → `consumed` (the one request it was for
 * went through), or `expired` (its time ran out first). It never goes back;
 * at most one per request is pending or satisfied (partial unique index). The key is kept as a SHA-256 digest: the
 * row only has to recognise the request, never to replay it.
 *
 * No token is stored: what ventSSO attested (`auth_time`, `amr`, `acr`) is.
 * The application role may read, open and advance a row, never delete one;
 * `ventpay:prune-kernel` removes them after `ventpay.retention.step_up_days`
 * as the owner — the fact itself stays in the hash-chained audit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('step_up_challenges', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->string('sso_sub', 128);
            $table->string('operation', 64);
            $table->char('idempotency_key_hash', 64);
            $table->char('body_hash', 64);
            $table->string('state', 16)->default('pending');
            $table->timestampTz('auth_time')->nullable();
            $table->jsonb('amr')->nullable();
            $table->string('acr', 64)->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('satisfied_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'livemode', 'sso_sub', 'operation', 'idempotency_key_hash'], 'step_up_challenges_binding_index');
        });

        DB::statement("alter table step_up_challenges add constraint step_up_challenges_state_check check (state in ('pending','satisfied','consumed','expired'))");
        // A satisfied or spent challenge has the evidence that satisfied it; a pending one has none.
        DB::statement("alter table step_up_challenges add constraint step_up_challenges_evidence_check check (
            (state = 'pending' and auth_time is null and satisfied_at is null and consumed_at is null)
            or (state = 'satisfied' and auth_time is not null and satisfied_at is not null and consumed_at is null)
            or (state = 'consumed' and auth_time is not null and satisfied_at is not null and consumed_at is not null)
            or (state = 'expired' and consumed_at is null))");
        // At most ONE live challenge per request: two parallel refusals cannot
        // open two, and the evidence read is the evidence spent (security review).
        DB::statement("create unique index step_up_challenges_one_live on step_up_challenges
            (tenant_id, livemode, sso_sub, operation, idempotency_key_hash, body_hash)
            where state in ('pending', 'satisfied')");
        DB::statement('alter table step_up_challenges add constraint step_up_challenges_hashes_check check (
            idempotency_key_hash ~ \'^[0-9a-f]{64}$\' and body_hash ~ \'^[0-9a-f]{64}$\')');

        TenantPolicy::apply('step_up_challenges', ['select', 'insert', 'update']);
        ModePolicy::apply('step_up_challenges');
    }

    public function down(): void
    {
        Schema::dropIfExists('step_up_challenges');
    }
};

<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A subscription a lost dispute moved to `unpaid`, and what became of it
 * (HUMAN-QUEUE #105, owner decision 2026-10-15).
 *
 * A lost dispute starts no dunning process — the document was paid — so the
 * entitlement ladder never reached it, and the subscription stayed read-only
 * for ever. This is the clock it lacked: held from the moment it moved, ended
 * when it is cancelled after `cancel_after_days` (a), restored by an owner or
 * finance person with a reason (b), or found no longer unpaid.
 *
 * One row per dispute. `ended_at` and `end_reason` are written once.
 *
 * The subscription FK is `(tenant_id, subscription_id)`, not world-aware:
 * `subscriptions` has no `(tenant_id, livemode, id)` key. The RESTRICTIVE mode
 * policy carries it — the hold is written in the same mode-bound session that
 * read the subscription, so a row naming another world's subscription could
 * only come from an owner-side write, and none exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dunning_dispute_holds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('subscription_id');
            $table->uuid('dispute_id');
            // Null only for a hold raised by a retry job queued before this
            // table existed, which did not carry the document.
            $table->uuid('billing_document_id')->nullable();
            $table->timestampTz('held_at');
            $table->timestampTz('ended_at')->nullable();
            $table->string('end_reason', 16)->nullable();
            // The restore's reason, by reference (`reasons`), never the text.
            $table->uuid('end_reason_ref')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'dispute_id']);
            $table->index(['tenant_id', 'livemode', 'ended_at', 'held_at']);
        });

        DB::statement("alter table dunning_dispute_holds add constraint dunning_dispute_holds_end_known
            check ((ended_at is null and end_reason is null) or (ended_at is not null and end_reason in ('canceled', 'restored', 'moved_on')))");

        DB::statement('alter table dunning_dispute_holds add constraint dunning_dispute_holds_subscription_fk
            foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade');

        TenantPolicy::apply('dunning_dispute_holds', ['select', 'insert', 'update']);
        ModePolicy::apply('dunning_dispute_holds');
    }

    public function down(): void
    {
        Schema::dropIfExists('dunning_dispute_holds');
    }
};

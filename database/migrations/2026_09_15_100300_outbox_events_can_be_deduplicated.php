<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A name for an event that may only be recorded once.
 *
 * Some events describe something that happened exactly once and can be
 * reported more than once: a payment confirmed by the call that made it and
 * again by a webhook, a settlement finished on a second attempt after the
 * first was interrupted. Announcing it twice makes the ledger book the money
 * twice.
 *
 * Nullable, because most events are not like that — an event per attempt is
 * exactly what the history is made of, and a unique key on all of them would
 * silently drop the second refusal of the same card.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->string('dedupe_key', 160)->nullable();
        });

        Schema::table('outbox_events', function (Blueprint $table): void {
            // The index, not a read-then-write: two workers finishing the same
            // interrupted settlement is precisely when this matters, and a
            // check in code loses that race.
            $table->unique(['tenant_id', 'dedupe_key']);
        });
    }

    public function down(): void
    {
        Schema::table('outbox_events', function (Blueprint $table): void {
            $table->dropUnique(['tenant_id', 'dedupe_key']);
            $table->dropColumn('dedupe_key');
        });
    }
};

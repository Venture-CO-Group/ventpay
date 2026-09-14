<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The other half of the dispute's two clocks.
 *
 * The resolution already had it; the opening did not — and the opening is the
 * leg that always exists. Every dispute is opened; only a won one is reversed.
 * So the mixed column was left on the commoner path, and the argument that
 * justified splitting the other one applies here word for word: a dispute
 * reaches us only through a webhook, with a queue, retries and a replay behind
 * it, and the gap between the provider's clock and ours is not bounded.
 *
 * `opened_at` keeps meaning "when this system recorded the opening", which is
 * what a support screen wants. This says when the provider took the money,
 * which is what the reconciliation windows on. Nullable, and the read model
 * requires it: a dispute whose opening moment we were never told is not a
 * movement yet, rather than a movement on the wrong day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->timestampTz('provider_opened_at')->nullable()->after('opened_at');
        });
    }

    public function down(): void
    {
        Schema::table('disputes', function (Blueprint $table): void {
            $table->dropColumn('provider_opened_at');
        });
    }
};

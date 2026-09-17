<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the key last changed, so a rotation can be a window rather than a cut.
 *
 * With one signature per delivery the consumer has to swap keys in the same
 * instant we do, and everything already climbing the ladder fails all the way
 * to the dead letter. With this, the previous key stays acceptable for a
 * configured overlap — long enough for a deploy, short enough that a leaked
 * key stops mattering.
 *
 * Nullable, because an endpoint that has never rotated has no such moment, and
 * "never" is not the same as "a long time ago".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->timestampTz('secret_rotated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn('secret_rotated_at');
        });
    }
};

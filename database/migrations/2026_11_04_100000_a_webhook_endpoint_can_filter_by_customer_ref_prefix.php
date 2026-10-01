<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which family app's `customer_ref` an endpoint owns (HUMAN-QUEUE #101).
 *
 * Every subscribed endpoint of a tenant received every `entitlement.changed`
 * / `subscription.*` event, `customer_ref` included — one family app's own
 * reference (`ventcookie:tenant_42`), visible on another app's endpoint the
 * moment a tenant runs two of them (PR #95 review, M6 family-integration).
 * This is the filter: an endpoint names the ONE prefix it owns, and
 * `HttpWebhookSender::fanOut()` withholds any other app's `customer_ref`
 * from it — see that class and `docs/webhook-consumers.md` 3.0.4.
 *
 * Nullable, and null means what it means everywhere else in this table —
 * "not configured" — which here is "receive everything", the behaviour
 * every existing endpoint already has. A migration that defaulted this to
 * anything else would silently stop delivery the day it ran.
 *
 * The shape, `^[a-z][a-z0-9-]*$`, mirrors the app-prefix half of
 * `Customers\Domain\ExternalRef`'s format — a lowercase slug, not the
 * `<prefix>:<opaque-id>` pair itself; the colon is never part of what is
 * stored here, only of what is compared against at delivery.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->string('customer_ref_prefix', 50)->nullable();
        });

        DB::statement(
            "alter table webhook_endpoints add constraint webhook_endpoints_customer_ref_prefix_is_a_slug
             check (customer_ref_prefix is null or customer_ref_prefix ~ '^[a-z][a-z0-9-]*$')"
        );
    }

    public function down(): void
    {
        Schema::table('webhook_endpoints', function (Blueprint $table): void {
            $table->dropColumn('customer_ref_prefix');
        });
    }
};

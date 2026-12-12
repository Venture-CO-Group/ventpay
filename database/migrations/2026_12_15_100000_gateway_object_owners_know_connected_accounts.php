<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Connect V3b (ADR 0012 11.): a merchant's connected account is claimed in the
 * owner register when ventPay creates it, so a Connect event — which names the
 * account and nothing of ours — finds its tenant the way every other event
 * does. Only the CHECK widens; no backfill: the accounts already on record were
 * created by the Null driver (no provider sends events for them) or refused by
 * the sandbox (#150).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table gateway_object_owners drop constraint gateway_object_owners_kind_known');
        DB::statement(
            "alter table gateway_object_owners add constraint gateway_object_owners_kind_known
             check (object_kind in ('payment_intent', 'refund', 'dispute', 'checkout_session', 'setup_intent', 'customer', 'connected_account'))"
        );
    }

    public function down(): void
    {
        // Refused rather than deleted (V3b review): these rows are the only way
        // a Connect event finds its merchant, and nothing would write them back.
        if (DB::table('gateway_object_owners')->where('object_kind', 'connected_account')->exists()) {
            throw new RuntimeException(
                'gateway_object_owners holds connected accounts; rolling back would orphan their merchants\' events.'
            );
        }
        DB::statement('alter table gateway_object_owners drop constraint gateway_object_owners_kind_known');
        DB::statement(
            "alter table gateway_object_owners add constraint gateway_object_owners_kind_known
             check (object_kind in ('payment_intent', 'refund', 'dispute', 'checkout_session', 'setup_intent', 'customer'))"
        );
    }
};

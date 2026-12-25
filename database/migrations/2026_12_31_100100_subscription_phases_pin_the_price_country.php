<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.3 (ADR 0008 6.): the country a phase's price was resolved for.
 *
 * Pinned when the phase opens — at creation, at a plan change, at a scheduled
 * change — and never rewritten, so a running subscription's price cannot move
 * because the customer's evidence did (specifikáció 7.4). Null is the existing
 * behaviour: no confirmed country, the currency's price.
 *
 * On the PHASE rather than on `subscription_items`, which the ADR names: the
 * billing run and the proration both read phases, one row per stretch, and a
 * pin on the item would price an earlier stretch at a later country.
 *
 * Zero-downtime and additive: a nullable column without a default is a catalog
 * change, no table rewrite. The check is NOT VALID and stays so — every
 * existing row is null by construction, so there is nothing to validate, and
 * VALIDATE as the non-superuser owner under FORCE RLS would see empty tables
 * and prove nothing either way.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table subscription_phases add column price_country char(2)');

        DB::statement(
            "alter table subscription_phases add constraint subscription_phases_price_country_iso
             check (price_country is null or price_country ~ '^[A-Z]{2}\$') not valid"
        );
    }

    public function down(): void
    {
        DB::statement('alter table subscription_phases drop constraint if exists subscription_phases_price_country_iso');
        DB::statement('alter table subscription_phases drop column if exists price_country');
    }
};

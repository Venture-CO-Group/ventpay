<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * v1.36.0 (BACKLOG V7a-utó / V7b-utó (2), HUMAN-QUEUE #155 (1)): Hungary's
 * `reduced` kind is TWO rates, 5% and 18%, and the exclusion constraint allowed
 * one `reduced` row in force per country.
 *
 * A refinement, not a new taxonomy: `kind` stays the category (standard,
 * reduced, zero, exempt — what `TaxContext` and the billing engine speak), and
 * the new, nullable `code` names one rate inside it (`reduced_5`,
 * `reduced_18`). The rate itself stays DATA in the row (11th prohibition): the
 * code is a name a merchant's tax profile cites, the basis points are the
 * row's.
 *
 * Expand-only and backward compatible: every existing row keeps `code` null and
 * is found exactly as before (`inForce('HU', 'reduced')` reads the row with no
 * code); the exclusion constraint is re-created over `coalesce(code, kind)`, so
 * every pair it refused before it still refuses, and two DIFFERENT codes of
 * one kind no longer collide. The swap runs in this migration's transaction:
 * there is no moment without the constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table tax_rates add column code varchar(20) null');

        // The code refines its OWN kind: `reduced_18` is a reduced rate, never a
        // standard one; lower case, a non-empty suffix — the shape a tax profile
        // can carry in its 20 characters.
        DB::statement(
            "alter table tax_rates add constraint tax_rates_code_refines_kind
             check (code is null or code ~ ('^' || kind || '_[a-z0-9]{1,12}\$'))"
        );

        DB::statement('alter table tax_rates drop constraint tax_rates_no_overlap');
        DB::statement(
            "alter table tax_rates add constraint tax_rates_no_overlap
             exclude using gist (
                 country with =,
                 (coalesce(code, kind)) with =,
                 daterange(valid_from, case when valid_to is null then null else valid_to + 1 end, '[)') with &&
             )"
        );

        DB::statement('create index tax_rates_code_index on tax_rates (country, code, valid_from) where code is not null');
    }

    public function down(): void
    {
        // Only sound while no coded row exists: the old constraint would refuse two of a kind.
        DB::statement('drop index if exists tax_rates_code_index');
        DB::statement('alter table tax_rates drop constraint tax_rates_no_overlap');
        DB::statement(
            "alter table tax_rates add constraint tax_rates_no_overlap
             exclude using gist (
                 country with =,
                 kind with =,
                 daterange(valid_from, case when valid_to is null then null else valid_to + 1 end, '[)') with &&
             )"
        );
        DB::statement('alter table tax_rates drop constraint tax_rates_code_refines_kind');
        DB::statement('alter table tax_rates drop column code');
    }
};

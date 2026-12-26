<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #178 (e): the price an MNB-derived phase was sold at.
 *
 * A country override needs no stored amount because a published version's
 * overrides are frozen; an FX-derived amount depends on a rate that moves, so
 * the amount itself is pinned, with its currency, the base currency it was
 * converted from (the tenant's setting may change later) and the quotations it
 * came from (ids into `fx_rates`, the oldest quotation's day) — the evidence the specification
 * asks for, and the reason a re-resolution never reads a rate again.
 *
 * All null is the existing behaviour. Either all six are set or none: a
 * half-pinned phase would price at a guess. Written with explicit `is not null`:
 * a CHECK that evaluates to NULL passes, and `amount > 0` on a null amount is NULL.
 *
 * Additive and zero-downtime: nullable columns without defaults. The check is
 * NOT VALID and stays so, for the reason the `price_country` migration gave —
 * every existing row is all-null, and VALIDATE as the non-superuser owner under
 * FORCE RLS would see empty tables and prove nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table subscription_phases
            add column price_source text,
            add column price_amount_minor bigint,
            add column price_currency char(3),
            add column price_base_currency char(3),
            add column price_fx_rate_ids jsonb,
            add column price_fx_quote_date date');

        // Every branch spells out `is not null`: a CHECK that evaluates to NULL
        // passes, so `price_source = 'fx_derived'` on a null source, or
        // `amount > 0` on a null amount, would let a half-pinned row through.
        DB::statement("alter table subscription_phases add constraint subscription_phases_fx_pin_whole
            check (
                (price_source is null and price_amount_minor is null and price_currency is null
                    and price_base_currency is null and price_fx_rate_ids is null and price_fx_quote_date is null)
                or (price_source is not null and price_source = 'fx_derived'
                    and price_amount_minor is not null and price_amount_minor > 0
                    and price_currency is not null and price_currency ~ '^[A-Z]{3}\$'
                    and price_base_currency is not null and price_base_currency ~ '^[A-Z]{3}\$'
                    and price_currency <> price_base_currency
                    and price_fx_rate_ids is not null and jsonb_typeof(price_fx_rate_ids) = 'array'
                    and jsonb_array_length(price_fx_rate_ids) > 0
                    and price_fx_quote_date is not null)
            ) not valid");
    }

    public function down(): void
    {
        DB::statement('alter table subscription_phases drop constraint if exists subscription_phases_fx_pin_whole');
        DB::statement('alter table subscription_phases
            drop column if exists price_source,
            drop column if exists price_amount_minor,
            drop column if exists price_currency,
            drop column if exists price_base_currency,
            drop column if exists price_fx_rate_ids,
            drop column if exists price_fx_quote_date');
    }
};

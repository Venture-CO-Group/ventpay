<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * M7.4 (ADR 0008 1.): `prices.tax_behavior`, exclusive (default) or inclusive.
 *
 * The prompt's nullable -> backfill -> NOT NULL is collapsed into ONE metadata
 * step: `add column ... not null default 'exclusive'` is a catalogue change on
 * PostgreSQL 11+ (a constant default is stored once and read for every existing
 * row), so there is no rewrite, no long lock and — the point — no backfill to
 * run. A backfill as the non-superuser owner under FORCE RLS would see empty
 * tables and update nothing, quietly; the default needs no row visible.
 *
 * The CHECK is NOT VALID and stays so, as the price-country migration did: it
 * binds every new and changed row from now on, every existing row is
 * 'exclusive' by construction, and VALIDATE as the owner under FORCE RLS would
 * see nothing and prove nothing.
 *
 * A published version's price is frozen by the existing trigger, so the
 * behaviour is frozen with it.
 *
 * `billing_document_lines.gross_amount_minor` is the other half: the listed
 * gross of a line priced tax-inclusive (null for every other line). The line's
 * own `amount_minor` is its NET, so `amount + tax = gross` is the invariant,
 * and it is also what lets a parked draft (tax not decided yet: amount = gross,
 * tax = 0) be re-assessed later from the gross.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table prices add column tax_behavior text not null default 'exclusive'");

        DB::statement(
            "alter table prices add constraint prices_tax_behavior_known
             check (tax_behavior in ('exclusive', 'inclusive')) not valid"
        );

        DB::statement('alter table billing_document_lines add column gross_amount_minor bigint');

        DB::statement(
            'alter table billing_document_lines add constraint billing_document_lines_gross_is_net_plus_tax
             check (gross_amount_minor is null or amount_minor + tax_amount_minor = gross_amount_minor) not valid'
        );
    }

    public function down(): void
    {
        DB::statement('alter table billing_document_lines drop constraint if exists billing_document_lines_gross_is_net_plus_tax');
        DB::statement('alter table billing_document_lines drop column if exists gross_amount_minor');
        DB::statement('alter table prices drop constraint if exists prices_tax_behavior_known');
        DB::statement('alter table prices drop column if exists tax_behavior');
    }
};

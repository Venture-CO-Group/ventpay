<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The provider list opens by exactly one name.
 *
 * `gateway_accounts.provider` is a closed CHECK, and the original migration
 * says why: a new name there is a deliberate act that makes somebody look. This
 * is that act — and the fact that the second adapter needed a MIGRATION is
 * itself a result of the phase's litmus test. The plan's prohibition was that
 * no line under `Payments/Domain` may change to make room for a second gateway,
 * and none did; the schema is a different matter, and a closed list is the
 * right shape for it. A provider nobody wrote down is a provider nobody
 * reviewed.
 *
 * Deliberately NOT a generic "any string" column. The constraint is what stops
 * a typo becoming a second account for a provider that does not exist, and what
 * makes `GatewayFactory`'s list and the database's list one decision rather
 * than two.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table gateway_accounts drop constraint gateway_accounts_provider_known');

        DB::statement(
            "alter table gateway_accounts add constraint gateway_accounts_provider_known
             check (provider in ('stripe', 'simplepay'))"
        );
    }

    public function down(): void
    {
        // Refuses rather than silently orphaning: a row naming the provider
        // being removed would fail the narrowed constraint anyway, and the
        // error a migration raises about its own data is more useful than the
        // one Postgres raises about a check.
        /** @var object{total: int}|null $rows */
        $rows = DB::selectOne("select count(*) as total from gateway_accounts where provider = 'simplepay'");

        if ($rows !== null && (int) $rows->total > 0) {
            throw new RuntimeException(
                'gateway_accounts still holds '.$rows->total." row(s) naming 'simplepay'; "
                .'removing the name would leave them unreferenceable. Decide what happens to those '
                .'accounts first.'
            );
        }

        DB::statement('alter table gateway_accounts drop constraint gateway_accounts_provider_known');

        DB::statement(
            "alter table gateway_accounts add constraint gateway_accounts_provider_known
             check (provider in ('stripe'))"
        );
    }
};

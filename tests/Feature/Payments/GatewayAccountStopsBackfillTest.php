<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * HUMAN-QUEUE #95 (b, e), PR #101 review round 2 BLOCKING: the migration
 * backfill that gives an already-stopped `gateway_accounts` row its first
 * `gateway_account_stops` event ran EMPTY in production — `gateway_accounts`
 * is under FORCE ROW LEVEL SECURITY, the migration binds no session tenant,
 * and the production table owner is not BYPASSRLS, so a plain SELECT there
 * sees zero rows, silently, and inserts nothing. CI stayed green only
 * because the local/CI owner role IS BYPASSRLS, the same limitation
 * `DisputeReasonBackfillTest` already names for its own migration.
 *
 * `CommitsToDatabase`, not `RefreshesSchema`: proving the guard actually
 * fires needs the ALTER TABLE statement to run on a role that genuinely
 * lacks the privilege to lift FORCE — the application connection, a real,
 * separate session from whichever one a transaction-wrapped test would hold
 * the fixture row in.
 */
beforeEach(function () {
    $this->useCommittedSchema();
    $this->owner = DB::connection('pgsql_owner');
});

afterEach(function () {
    $this->clearCommittedData();
});

it('a backfill() hangos RuntimeException-t dob, ha a szerepkör nem emelheti fel a FORCE RLS-t — nem csendes nulla sort', function () {
    $migration = require database_path('migrations/2026_11_08_100000_create_gateway_account_stops.php');

    $tenantId = (string) Str::uuid();
    $this->owner->table('tenants')->insert([
        'id' => $tenantId, 'slug' => 'backfill-'.Str::random(6), 'name' => 'Backfill Kft.',
        'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $accountId = (string) Str::uuid();
    $this->owner->table('gateway_accounts')->insert([
        'id' => $accountId, 'tenant_id' => $tenantId, 'provider' => 'stripe',
        'external_account_id' => 'acct_backfill_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Backfill sandbox', 'new_charges_stopped_at' => now(), 'new_charges_stopped_reason_ref' => (string) Str::uuid(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $backfillMethod = new ReflectionMethod($migration, 'backfill');

    // Az ALKALMAZÁS-KAPCSOLATON — nem az owneren —, aminek nincs joga
    // levenni a FORCE-ot a `gateway_accounts`-ról: pontosan az a szerepkör,
    // amelyik a migráció tulajdonosi feltevését megsérti, ha egy éles
    // telepítés owner szerepköre nem superuser.
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql');

    try {
        expect(fn () => $backfillMethod->invoke($migration))
            ->toThrow(RuntimeException::class, 'row level security hides part of gateway_accounts');
    } finally {
        DB::setDefaultConnection($previousConnection);
    }
});

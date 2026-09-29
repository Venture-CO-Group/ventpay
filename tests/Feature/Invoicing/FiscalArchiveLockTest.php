<?php

declare(strict_types=1);

use App\Support\Fiscal\FiscalArchiveLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * NIT: `acquire()` polls `pg_try_advisory_lock` with a BOUNDED wait rather
 * than blocking on `pg_advisory_lock` for ever — a command stuck holding this
 * lock must not wedge every other tenant's run behind it indefinitely.
 */
it('szabadon azonnal megszerzi a zárat', function () {
    $tenantId = (string) Str::uuid();

    FiscalArchiveLock::acquire(DB::connection(), $tenantId);
    FiscalArchiveLock::release(DB::connection(), $tenantId);

    expect(true)->toBeTrue();
});

it('ha valaki más tartja, KORLÁTOZOTT ideig vár, aztán kivétellel száll ki — nem vár örökké', function () {
    $tenantId = (string) Str::uuid();

    // Egy MÁSIK kapcsolat tartja a zárat, a teszt végéig.
    $holder = DB::connection('pgsql_owner');
    $taken = $holder->selectOne(
        'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
        [FiscalArchiveLock::NAMESPACE, $tenantId],
    );
    expect($taken->taken)->toBeTrue();

    try {
        $started = microtime(true);

        expect(fn () => FiscalArchiveLock::acquire(DB::connection(), $tenantId, 0.3))
            ->toThrow(RuntimeException::class, "tenant '{$tenantId}'");

        // Néhány tized másodperc, NEM 30 (az alapértelmezett) és NEM
        // végtelen.
        expect(microtime(true) - $started)->toBeLessThan(2.0);
    } finally {
        $holder->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
            FiscalArchiveLock::NAMESPACE, $tenantId,
        ]);
    }
});

it('release() után egy másik kapcsolat azonnal megszerzi', function () {
    $tenantId = (string) Str::uuid();

    FiscalArchiveLock::acquire(DB::connection(), $tenantId);
    FiscalArchiveLock::release(DB::connection(), $tenantId);

    $attempt = DB::connection('pgsql_owner')->selectOne(
        'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
        [FiscalArchiveLock::NAMESPACE, $tenantId],
    );

    expect($attempt->taken)->toBeTrue();

    DB::connection('pgsql_owner')->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
        FiscalArchiveLock::NAMESPACE, $tenantId,
    ]);
});

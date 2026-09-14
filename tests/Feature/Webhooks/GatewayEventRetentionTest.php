<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * `ventpay.retention.gateway_events_months` huszonnégy hónapot mond, és eddig
 * semmi nem hajtotta végre. Egy megőrzési szabály, amire nincs kód, az a
 * „örökre megtartjuk" szabály jobb kalapban.
 *
 * Itt élesebb a tét, mint máshol: ezek a sorok egy szolgáltató szó szerinti
 * üzenetét tartják egy megnevezett vevő fizetéséről, granttel append-only-k, és
 * nincs bérlőjük — tehát sem egy bérlő megszűnése, sem egy törlési kérés nem
 * ér el hozzájuk.
 *
 * Két kapcsolat kell hozzá: a takarítás a tulajdonosé, a sorokat viszont az
 * alkalmazás írta. Egy visszagörgetett tranzakcióban a kettő nem látja egymást.
 */
beforeEach(function () {
    $this->useCommittedSchema();
    Carbon::setTestNow(Carbon::parse('2026-09-16T12:00:00Z'));
});

afterEach(function () {
    Carbon::setTestNow();
    $this->clearCommittedData();
});

function stored_gateway_event(string $state, Carbon $receivedAt): string
{
    $id = (string) Str::uuid();
    $owner = DB::connection('pgsql_owner');

    $owner->table('gateway_events')->insert([
        'id' => $id,
        'provider' => 'stripe',
        'external_event_id' => 'evt_'.Str::random(12),
        'type' => 'payment_intent.succeeded',
        'payload' => '{"id":"evt"}',
        'payload_digest' => hash('sha256', '{"id":"evt"}'),
        'object_reference' => 'pi_probe',
        'received_at' => $receivedAt,
        'created_at' => $receivedAt,
    ]);

    $owner->table('gateway_event_processing')->insert([
        'gateway_event_id' => $id,
        'state' => $state,
        'attempts' => 0,
        'processed_at' => in_array($state, ['processed', 'ignored'], true) ? $receivedAt : null,
        'failed_at' => $state === 'failed' ? $receivedAt : null,
        'created_at' => $receivedAt,
        'updated_at' => $receivedAt,
    ]);

    return $id;
}

function remaining_events(): int
{
    return DB::connection('pgsql_owner')->table('gateway_events')->count();
}

it('a megőrzési időn túli, lezárt eseményt eltakarítja', function () {
    stored_gateway_event('processed', Carbon::now()->subMonths(25));
    stored_gateway_event('ignored', Carbon::now()->subMonths(30));

    $this->artisan('ventpay:prune-gateway-events')->assertSuccessful();

    expect(remaining_events())->toBe(0)
        ->and(DB::connection('pgsql_owner')->table('gateway_event_processing')->count())->toBe(0);
});

it('a megőrzési időn belülit nem bántja', function () {
    stored_gateway_event('processed', Carbon::now()->subMonths(23));

    $this->artisan('ventpay:prune-gateway-events')->assertSuccessful();

    expect(remaining_events())->toBe(1);
});

it('a nyitott kérdést akkor sem, ha régi', function () {
    // Egy függőben maradt vagy holtlevélbe került esemény nyitott kérdés, és a
    // nyers törzs az, amiből megválaszolható. Kitörölve nem a rekordot
    // semmisítjük meg, hanem a bizonyítékot.
    stored_gateway_event('pending', Carbon::now()->subMonths(30));
    stored_gateway_event('failed', Carbon::now()->subMonths(30));

    $this->artisan('ventpay:prune-gateway-events')->assertSuccessful();

    expect(remaining_events())->toBe(2);
});

it('a próbafutás semmit nem töröl, de megmondja, mennyit törölne', function () {
    stored_gateway_event('processed', Carbon::now()->subMonths(25));

    $this->artisan('ventpay:prune-gateway-events', ['--dry-run' => true])
        ->expectsOutputToContain('1 gateway event(s) would be deleted.')
        ->assertSuccessful();

    expect(remaining_events())->toBe(1);
});

it('a takarítás nyomot hagy — bérlő nélküli, append-only táblán', function () {
    stored_gateway_event('processed', Carbon::now()->subMonths(25));

    $this->artisan('ventpay:prune-gateway-events')->assertSuccessful();

    /** @var object{command: string, target: string, affected: int, actor_type: string, options: string} $run */
    $run = DB::connection('pgsql_owner')->table('maintenance_runs')->first();

    expect($run->command)->toBe('ventpay:prune-gateway-events')
        ->and($run->target)->toBe('gateway_events')
        ->and((int) $run->affected)->toBe(1)
        // A típus, nem csak az azonosító: egy ütemezett futásnak nincs
        // azonosítója, és egy örökké null mező nem mond semmit arról, ki
        // futtatta.
        ->and($run->actor_type)->toBe('system')
        ->and($run->options)->toContain('retention_months');
});

it('ami nem történt, arról nem is marad nyom', function () {
    stored_gateway_event('processed', Carbon::now()->subMonths(23));

    $this->artisan('ventpay:prune-gateway-events')->assertSuccessful();

    expect(DB::connection('pgsql_owner')->table('maintenance_runs')->count())->toBe(0);
});

it('a nyomvonalat az alkalmazás-role nem írhatja át és nem törölheti', function () {
    foreach (['update', 'delete', 'truncate'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(?, ?, ?) as granted',
            [config('ventpay.tenancy.app_role'), 'maintenance_runs', $privilege]
        );

        expect($result->granted)->toBeFalse("maintenance_runs: {$privilege} jog van");
    }
});

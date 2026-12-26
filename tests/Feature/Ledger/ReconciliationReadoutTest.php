<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.10: what the accounting report may say about a month's reconciliation —
 * read from the runs the daily job already wrote, never from a new call to
 * the provider, and by the SAME coverage rule the close enforces.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-05T10:00:00Z'));

    $this->tenant = Tenant::create(['slug' => 'readout', 'name' => 'Readout', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

afterEach(fn () => Carbon::setTestNow());

function readout_run(object $test, string $start, string $end, string $state = 'completed', string $currency = 'HUF', int $provider = 5_000, int $recorded = 5_000, ?int $ledger = 5_000): string
{
    $id = (string) Str::uuid();

    DB::table('reconciliation_runs')->insert([
        'id' => $id, 'tenant_id' => $test->tenant->id, 'provider' => 'stripe',
        'period_start' => $start, 'period_end' => $end, 'state' => $state,
        'provider_total_minor' => $provider, 'recorded_total_minor' => $recorded, 'ledger_total_minor' => $ledger,
        'currency' => $currency, 'item_count' => 0, 'started_at' => $end, 'finished_at' => $end,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function readout_item(object $test, string $runId, string $state = 'open'): void
{
    DB::table('reconciliation_items')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'reconciliation_run_id' => $runId,
        'type' => 'amount_mismatch', 'external_reference' => 'x', 'internal_reference' => 'y', 'provider_reference' => (string) Str::uuid(),
        'amount_minor' => 100, 'currency' => 'HUF', 'state' => $state,
        'explanation' => $state === 'explained' ? 'a szolgáltató késve könyvelt' : null,
        'explained_by' => $state === 'explained' ? 'sso|finance-1' : null,
        'explained_at' => $state === 'explained' ? now() : null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
}

it('a hónap lefedett, ha a lezárt futások hézag nélkül kiadják az egész ablakot', function () {
    readout_run($this, '2026-05-01T00:00:00+02:00', '2026-05-16T00:00:00+02:00');
    readout_run($this, '2026-05-16T00:00:00+02:00', '2026-06-01T00:00:00+02:00');

    $month = app(ReconciliationReadout::class)->forMonth(2026, 5);

    expect($month->covered)->toBeTrue()
        ->and($month->openItems)->toBe(0)
        ->and($month->closable())->toBeTrue()
        ->and($month->runs)->toHaveCount(2)
        ->and($month->runs[0]->providerTotalMinor)->toBe(5_000)
        ->and($month->runs[0]->ledgerTotalMinor)->toBe(5_000);
});

it('hézag esetén nem lefedett, és megmondja, meddig ér a lefedettség', function () {
    readout_run($this, '2026-05-01T00:00:00+02:00', '2026-05-10T00:00:00+02:00');

    $month = app(ReconciliationReadout::class)->forMonth(2026, 5);

    expect($month->covered)->toBeFalse()
        ->and($month->closable())->toBeFalse()
        ->and($month->coveredUntil?->toIso8601String())->toBe('2026-05-09T22:00:00+00:00');
});

it('a nyitott tétel megakadályozza a zárhatóságot, a megmagyarázott nem', function () {
    $run = readout_run($this, '2026-05-01T00:00:00+02:00', '2026-06-01T00:00:00+02:00');
    readout_item($this, $run, 'open');
    readout_item($this, $run, 'explained');

    $month = app(ReconciliationReadout::class)->forMonth(2026, 5);

    expect($month->covered)->toBeTrue()
        ->and($month->openItems)->toBe(1)
        ->and($month->closable())->toBeFalse();
});

it('a hibás futás nem fedi le a hónapot', function () {
    readout_run($this, '2026-05-01T00:00:00+02:00', '2026-06-01T00:00:00+02:00', state: 'failed');

    expect(app(ReconciliationReadout::class)->forMonth(2026, 5)->covered)->toBeFalse();
});

it('a jövőbe nyúló futás nem fedi le azt, ami még meg sem történt', function () {
    // Finished on 5 June, it cannot vouch for the days up to 30 June.
    Carbon::setTestNow(Carbon::parse('2026-06-05T10:00:00Z'));
    DB::table('reconciliation_runs')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'period_start' => '2026-06-01T00:00:00+02:00', 'period_end' => '2026-07-01T00:00:00+02:00', 'state' => 'completed',
        'provider_total_minor' => 0, 'recorded_total_minor' => 0, 'ledger_total_minor' => 0, 'currency' => 'HUF',
        'item_count' => 0, 'started_at' => '2026-06-05T10:00:00Z', 'finished_at' => '2026-06-05T10:00:00Z',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(ReconciliationReadout::class)->forMonth(2026, 6)->covered)->toBeFalse();
});

it('a lezárt hónap lezártként jelenik meg', function () {
    readout_run($this, '2026-05-01T00:00:00+02:00', '2026-06-01T00:00:00+02:00');
    app(Reconciliation::class)->close(2026, 5, 'sso|finance-1');

    $month = app(ReconciliationReadout::class)->forMonth(2026, 5);

    expect($month->closed)->toBeTrue();
});

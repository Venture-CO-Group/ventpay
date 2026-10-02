<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * The gateway account's own stop/resume history (HUMAN-QUEUE #95 b, e; owner
 * decision of 2026-10-01): a stored, append-only record of every stop and
 * resume — `gateway_accounts.new_charges_stopped_at` alone only ever holds
 * the CURRENT stop, overwritten the moment the account resumes, and both (b)
 * the resumed account's extended first-charge window and (e) the dunning
 * ladder's excluded stopped time need the whole history, not just today's.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->accountId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->accountId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->switch = app(GatewayAccountSwitch::class);
    $this->history = app(GatewayStopHistory::class);
});

afterEach(fn () => Carbon::setTestNow());

it('a tábla egyetlen oszlopa sem tarthat titkot, és kizárólag insert-et enged', function () {
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'gateway_account_stops')
        ->pluck('column_name')
        ->all();

    sort($columns);

    expect($columns)->toBe([
        'created_at', 'event', 'gateway_account_id', 'id', 'occurred_at', 'tenant_id', 'updated_at',
    ]);

    $privileges = DB::table('information_schema.role_table_grants')
        ->where('table_name', 'gateway_account_stops')
        ->where('grantee', config('ventpay.tenancy.app_role'))
        ->pluck('privilege_type')
        ->map(fn (string $p): string => strtolower($p))
        ->sort()
        ->values()
        ->all();

    expect($privileges)->toBe(['insert', 'select']);
});

it('leállítás egy „stopped" sort ír, visszaengedés egy „resumed" sort — nem módosítja az előzőt', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'karbantartás');

    Carbon::setTestNow(Carbon::parse('2026-05-03T10:00:00Z'));
    $this->switch->resumeNewCharges($this->accountId, 'vége');

    $rows = DB::table('gateway_account_stops')->orderBy('occurred_at')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->event)->toBe('stopped')
        ->and(Carbon::parse((string) $rows[0]->occurred_at)->equalTo(Carbon::parse('2026-05-01T10:00:00Z')))->toBeTrue()
        ->and($rows[1]->event)->toBe('resumed')
        ->and(Carbon::parse((string) $rows[1]->occurred_at)->equalTo(Carbon::parse('2026-05-03T10:00:00Z')))->toBeTrue();
});

it('egy már leállított fiók ismételt leállítása nem ír újabb sort — idempotens', function () {
    $this->switch->stopNewCharges($this->accountId, 'ok 1');
    $this->switch->stopNewCharges($this->accountId, 'ok 2');
    $this->switch->stopNewCharges($this->accountId, 'ok 3');

    expect(DB::table('gateway_account_stops')->count())->toBe(1);
});

it('a történet lezárt és NYITOTT intervallumot is visszaad', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'első leállás');

    Carbon::setTestNow(Carbon::parse('2026-05-02T00:00:00Z'));
    $this->switch->resumeNewCharges($this->accountId, 'első visszaengedés');

    Carbon::setTestNow(Carbon::parse('2026-05-10T00:00:00Z'));
    $this->switch->stopNewCharges($this->accountId, 'második leállás');
    // Nincs visszaengedve — ez a sor a jelenben is áll.

    Carbon::setTestNow(Carbon::parse('2026-05-15T00:00:00Z'));
    $intervals = $this->history->intervals();

    expect($intervals)->toHaveCount(2);

    usort($intervals, fn (StopInterval $a, StopInterval $b): int => $a->stoppedAt->timestamp <=> $b->stoppedAt->timestamp);

    expect($intervals[0]->stoppedAt->equalTo(Carbon::parse('2026-05-01T00:00:00Z')))->toBeTrue()
        ->and($intervals[0]->resumedAt?->equalTo(Carbon::parse('2026-05-02T00:00:00Z')))->toBeTrue()
        ->and($intervals[1]->stoppedAt->equalTo(Carbon::parse('2026-05-10T00:00:00Z')))->toBeTrue()
        ->and($intervals[1]->resumedAt)->toBeNull();
});

it('másik bérlő history-ja nem látszik', function () {
    $this->switch->stopNewCharges($this->accountId, 'ok');

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]));

    $this->context->bind($beta->id);

    expect(app(GatewayStopHistory::class)->intervals())->toBe([])
        ->and(DB::table('gateway_account_stops')->count())->toBe(0);
});

<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

/**
 * Owner decision, 2026-10-01: `integration_setups.abandon_reason` is emptied
 * past its retention window — the row, `abandoned_at` and every other field
 * stay.
 *
 * `RefreshesSchema`, not `RebuildsSchemaWithoutTransaction`
 * (`VentpayPruneMailDispatchesCommandTest`'s own choice): THIS command runs
 * on the application (default) connection, the same one the test itself
 * uses, because `integration_setups` already grants that role `update` — see
 * the command's own docblock.
 */
uses(RefreshesSchema::class);

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'iar-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    // The command runs on the SAME (default) connection the test's own
    // assertions do, and — correctly, for `schedule:run`'s sake — clears the
    // session variable once it is done with the last tenant it visited.
    // Re-bind after every call.
    $this->run = function (array $arguments = []): void {
        $this->artisan('ventpay:prune-integration-abandon-reasons', $arguments)->assertSuccessful();
        app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    };
});

/**
 * @return array<string, mixed>
 */
function integration_abandon_fixture(string $id, string $tenantId, ?string $reason, Carbon $abandonedAt, string $state = 'abandoned'): array
{
    return [
        'id' => $id,
        'tenant_id' => $tenantId,
        'state' => $state,
        'version' => 2,
        'app_name' => 'ventCookie',
        'customer_ref_prefix' => null,
        'abandoned_at' => $state === 'abandoned' ? $abandonedAt : null,
        'completed_at' => $state === 'completed' ? $abandonedAt : null,
        'abandon_reason' => $reason,
        'created_at' => $abandonedAt,
        'updated_at' => $abandonedAt,
    ];
}

it('a megőrzési időn túli indoklást kiüríti, a sort és az abandoned_at-ot megtartja', function () {
    $id = (string) Str::uuid();

    DB::table('integration_setups')->insert(
        integration_abandon_fixture($id, $this->tenant->id, 'Meggondolta magát.', now()->subDays(731))
    );

    ($this->run)();

    $row = DB::table('integration_setups')->where('id', $id)->first();

    expect($row)->not->toBeNull()
        ->and($row->abandon_reason)->toBeNull()
        ->and($row->state)->toBe('abandoned')
        ->and($row->abandoned_at)->not->toBeNull();
});

it('a megőrzési időn BELÜLI indoklást nem nyúlja', function () {
    $id = (string) Str::uuid();

    DB::table('integration_setups')->insert(
        integration_abandon_fixture($id, $this->tenant->id, 'Még friss.', now()->subDays(10))
    );

    ($this->run)();

    expect(DB::table('integration_setups')->where('id', $id)->value('abandon_reason'))->toBe('Még friss.');
});

it('nem-abandoned sort nem nyúl, még réginek álcázva sem', function () {
    $id = (string) Str::uuid();

    DB::table('integration_setups')->insert(
        integration_abandon_fixture($id, $this->tenant->id, null, now()->subDays(900), state: 'completed')
    );

    ($this->run)();

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('completed');
});

it('dry-run módban nem ír', function () {
    $id = (string) Str::uuid();

    DB::table('integration_setups')->insert(
        integration_abandon_fixture($id, $this->tenant->id, 'Törölni való.', now()->subDays(731))
    );

    ($this->run)(['--dry-run' => true]);

    expect(DB::table('integration_setups')->where('id', $id)->value('abandon_reason'))->toBe('Törölni való.');
});

it('minden érintett tenant sorát eléri', function () {
    $other = Tenant::create(['slug' => 'iar-beta', 'name' => 'Beta', 'timezone' => 'Europe/Vienna']);

    $idA = (string) Str::uuid();
    DB::table('integration_setups')->insert(
        integration_abandon_fixture($idA, $this->tenant->id, 'A', now()->subDays(731))
    );

    app(TenantContext::class)->bind($other->id, Mode::Test);
    $idB = (string) Str::uuid();
    DB::table('integration_setups')->insert(
        integration_abandon_fixture($idB, $other->id, 'B', now()->subDays(731))
    );

    ($this->run)();

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    expect(DB::table('integration_setups')->where('id', $idA)->value('abandon_reason'))->toBeNull();

    app(TenantContext::class)->bind($other->id, Mode::Test);
    expect(DB::table('integration_setups')->where('id', $idB)->value('abandon_reason'))->toBeNull();
});

it('nulla vagy negatív megőrzési idő mellett elutasít, és nem ír (NIT, packet 2 review 2. kör)', function (int $days) {
    config()->set('ventpay.retention.integration_abandon_reason_days', $days);

    $id = (string) Str::uuid();
    DB::table('integration_setups')->insert(
        integration_abandon_fixture($id, $this->tenant->id, 'Most adták fel.', now())
    );

    $this->artisan('ventpay:prune-integration-abandon-reasons')->assertFailed();
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    expect(DB::table('integration_setups')->where('id', $id)->value('abandon_reason'))->toBe('Most adták fel.');
})->with([0, -1, -30]);

it('a futásról maintenance_runs sort ír', function () {
    DB::table('integration_setups')->insert(
        integration_abandon_fixture((string) Str::uuid(), $this->tenant->id, 'X', now()->subDays(731))
    );

    ($this->run)();

    expect(DB::table('maintenance_runs')->where('command', 'ventpay:prune-integration-abandon-reasons')->count())->toBe(1);
});

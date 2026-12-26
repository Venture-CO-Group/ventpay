<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #178 (e): the per-tenant `fx_fallback_enabled` switch has no
 * admin screen to live on, so it is an audited artisan command.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
});

function fx_fallback_state(string $tenantId): bool
{
    return app(TenantContext::class)->runFor($tenantId, fn () => app(TenantSettings::class)->fxFallbackEnabled(), Mode::Test);
}

function fx_fallback_audits(string $tenantId): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('audit_logs')->where('action', 'tenant.fx_fallback_changed')->orderBy('created_at')->get()->all(), Mode::Test);
}

it('bekapcsolja és kikapcsolja, mindkettőt auditálja', function () {
    $this->artisan('ventpay:set-tenant-fx-fallback', ['tenant' => 'vemoa', 'state' => 'on'])->assertSuccessful();
    expect(fx_fallback_state($this->tenant->id))->toBeTrue();

    $this->artisan('ventpay:set-tenant-fx-fallback', ['tenant' => 'vemoa', 'state' => 'off'])->assertSuccessful();
    expect(fx_fallback_state($this->tenant->id))->toBeFalse();

    $audits = fx_fallback_audits($this->tenant->id);
    expect($audits)->toHaveCount(2)
        ->and(json_decode((string) $audits[0]->changes, true))->toBe(['enabled' => [false, true]])
        ->and(json_decode((string) $audits[1]->changes, true))->toBe(['enabled' => [true, false]]);
});

it('ismeretlen bérlőt és ismeretlen állapotot elutasít, semmit nem ír', function (array $args) {
    $this->artisan('ventpay:set-tenant-fx-fallback', $args)->assertFailed();

    expect(fx_fallback_state($this->tenant->id))->toBeFalse()
        ->and(fx_fallback_audits($this->tenant->id))->toBe([]);
})->with([
    'ismeretlen bérlő' => [['tenant' => 'nincs', 'state' => 'on']],
    'ismeretlen állapot' => [['tenant' => 'vemoa', 'state' => 'maybe']],
]);

it('az azonos állapot ismételt beállítása nem új auditsor', function () {
    $this->artisan('ventpay:set-tenant-fx-fallback', ['tenant' => 'vemoa', 'state' => 'on'])->assertSuccessful();
    $this->artisan('ventpay:set-tenant-fx-fallback', ['tenant' => 'vemoa', 'state' => 'on'])->assertSuccessful();

    expect(fx_fallback_audits($this->tenant->id))->toHaveCount(1);
});

it('az egyik bérlő beállítása a másikat nem érinti', function () {
    $other = Tenant::create(['slug' => 'other', 'name' => 'Other', 'timezone' => 'UTC']);
    $this->artisan('ventpay:set-tenant-fx-fallback', ['tenant' => 'vemoa', 'state' => 'on'])->assertSuccessful();

    expect(fx_fallback_state($other->id))->toBeFalse();
});

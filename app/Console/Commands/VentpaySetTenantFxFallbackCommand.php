<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;

/**
 * A tenant's `fx_fallback_enabled` (HUMAN-QUEUE #178 (e), owner decision
 * 2026-12-26): whether a plan without a price in the requested currency may be
 * sold at an MNB-derived one. Off by default; audited. There is no tenant
 * settings screen to put it on, so it is a command.
 *
 * Switching it off does not re-price anything: a derived price is pinned on the
 * phase it opened with, and only a NEW phase asks the switch.
 */
final class VentpaySetTenantFxFallbackCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:set-tenant-fx-fallback
        {tenant : The tenant slug}
        {state : on or off}';

    /** @var string */
    protected $description = 'Switch a tenant\'s MNB-derived fallback price (fx_fallback_enabled) on or off';

    public function handle(TenantDirectory $directory, TenantContext $tenants, TenantSettings $settings, AuditLog $audit): int
    {
        $slug = (string) $this->argument('tenant');
        $state = strtolower((string) $this->argument('state'));

        if (! in_array($state, ['on', 'off'], true)) {
            $this->components->error("The state is 'on' or 'off', not '{$state}'.");

            return self::FAILURE;
        }

        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        $enabled = $state === 'on';

        // The write and its audit row in one tenant-bound run: `audit_logs` is
        // shared by both worlds, so Mode::Test is as good as any.
        $changed = $tenants->runFor($tenant->id, function () use ($settings, $audit, $enabled): bool {
            $before = $settings->fxFallbackEnabled();

            if ($before === $enabled) {
                return false;
            }

            $settings->setFxFallbackEnabled($enabled);

            $audit->recordChange(
                action: 'tenant.fx_fallback_changed',
                resourceType: 'tenant_settings',
                resourceId: null,
                actor: AuditActor::system(),
                before: ['enabled' => $before],
                after: ['enabled' => $enabled],
            );

            return true;
        }, Mode::Test);

        $this->components->info($changed
            ? "Tenant {$slug}: fx_fallback_enabled is now {$state}."
            : "Tenant {$slug}: fx_fallback_enabled was already {$state}.");

        return self::SUCCESS;
    }
}

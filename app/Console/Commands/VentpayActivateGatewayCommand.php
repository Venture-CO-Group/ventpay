<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Choose which gateway a tenant charges through, per world (owner decision,
 * 2026-11-01). The owner's act, audited with the reason: new charges and new
 * cards go through the chosen provider's account; refunds and renewals of
 * cards saved at the previous gateway stay with it.
 *
 * The account must already be on record (`ventpay:register-gateway-account`),
 * which is where the deployment's credential for that provider was checked
 * against the provider itself.
 */
final class VentpayActivateGatewayCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:activate-gateway
        {tenant : The tenant slug}
        {provider : The gateway (an adapter name); an account of it must be on record}
        {--reason= : Why (required; audited by reference)}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Make a registered gateway account the tenant\'s gateway for new charges and new cards';

    public function handle(TenantDirectory $directory, TenantContext $tenants, GatewayAccountSwitch $switch): int
    {
        try {
            $mode = $this->chosenMode();
        } catch (RuntimeException|InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $slug = (string) $this->argument('tenant');
        $provider = (string) $this->argument('provider');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        try {
            $active = $tenants->runFor($tenant->id, function () use ($switch, $provider): string {
                $account = collect(app(GatewayAccountBrowse::class)->all())
                    ->first(fn ($view): bool => $view->provider === $provider && $view->livemode === app(TenantContext::class)->mode()->isLive());

                if ($account === null) {
                    throw new InvalidArgumentException(
                        "No {$provider} account is on record for this tenant and world; register it first "
                        ."(ventpay:register-gateway-account {tenant} {$provider})."
                    );
                }

                $switch->activate($account->id, (string) $this->option('reason'));

                return app(GatewayProviders::class)->active();
            }, $mode);
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$slug}: new charges and new cards now go through {$active} ({$mode->value}).");

        return self::SUCCESS;
    }
}

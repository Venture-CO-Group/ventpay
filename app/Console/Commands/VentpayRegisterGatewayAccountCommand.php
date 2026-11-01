<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Record the provider account the configured key reaches, for one tenant
 * (HUMAN-QUEUE #109 b). Charging refuses without it.
 */
final class VentpayRegisterGatewayAccountCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:register-gateway-account
        {tenant : The tenant slug}
        {provider? : The gateway; defaults to the configured driver}
        {--replace : Re-point a recorded account to the one the key reaches (go-live; audited)}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Record the gateway account the configured credential reaches, for a tenant';

    public function handle(TenantDirectory $directory, TenantContext $tenants, GatewayAccountRegistration $registration): int
    {
        $mode = $this->chosenMode();

        $slug = (string) $this->argument('tenant');
        $tenant = null;

        foreach ($directory->all() as $candidate) {
            if ($candidate->slug === $slug) {
                $tenant = $candidate;
            }
        }

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        try {
            $account = $tenants->runFor($tenant->id, fn (): string => $registration->register($this->provider(), (bool) $this->option('replace')), $mode);
        } catch (QueryException) {
            // A concurrent registration won the unique (tenant, provider) race.
            // First: a QueryException is a RuntimeException too, and its message
            // carries the statement.
            $this->components->error('Another registration for this tenant ran at the same time; run it again to verify.');

            return self::FAILURE;
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$slug}: {$this->provider()} account {$account} on record.");

        return self::SUCCESS;
    }

    private function provider(): string
    {
        $given = $this->argument('provider');

        return is_string($given) && $given !== '' ? $given : app(GatewayProviders::class)->configured();
    }
}

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Throwable;

/**
 * Tokens whose day has passed (specifikáció 16.2).
 *
 * Tenant by tenant, each inside its own failure boundary: expiry across the
 * platform must not stop because one tenant's data is in a shape nobody
 * expected — the rest would keep balances that are no longer real, and the
 * ledger would keep a liability that has ended.
 */
final class VentpayExpireTokensCommand extends Command
{
    protected $signature = 'ventpay:expire-tokens {--tenant= : Only this tenant}';

    protected $description = 'Expire token lots whose day has passed, oldest first.';

    public function handle(TenantDirectory $tenants, TenantContext $context, TokenWallets $wallets): int
    {
        $only = $this->option('tenant');
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            try {
                $expired = $context->runFor($tenant->id, fn (): int => $wallets->expire(Date::now()));

                if ($expired > 0) {
                    $this->line($tenant->slug.': '.$expired.' token(s) expired.');
                }
            } catch (Throwable $e) {
                $failed++;

                $this->error($tenant->slug.': expiry failed ('.$e::class.').');
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}

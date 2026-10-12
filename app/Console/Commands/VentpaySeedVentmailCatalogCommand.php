<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Console\Command;

/**
 * ventMail's real plans (owner decision 2026-10-12, HUMAN-QUEUE #112): fixed
 * monthly prices per currency, set one by one — never converted. Free is 0 in
 * every currency. The feature limits are the TEST plans' placeholders until
 * the owner sets them. Next to the TEST plans, which stay.
 */
final class VentpaySeedVentmailCatalogCommand extends Command
{
    use SeedsVentmailPlans;

    /** @var string */
    protected $signature = 'ventpay:seed-ventmail-catalog';

    /** @var string */
    protected $description = 'Seed ventMail\'s real plans (Free/Pro/Business, fixed HUF/EUR/USD prices)';

    /** @var array<string, array{string, array<string, int|null>, array<string, int>}> */
    private const PLANS = [
        'free' => ['Free', [
            'sends_counter' => 1_000, 'journeys' => 0, 'custom_domain' => 0,
            'dedicated_ip' => 0, 'inbound_routes' => 0, 'validation_bulk' => 0,
        ], ['HUF' => 0, 'EUR' => 0, 'USD' => 0]],
        'pro' => ['Pro', [
            'sends_counter' => 50_000, 'journeys' => null, 'custom_domain' => null,
            'dedicated_ip' => 0, 'inbound_routes' => null, 'validation_bulk' => null,
        ], ['HUF' => 5_990, 'EUR' => 1_600, 'USD' => 1_800]],
        'business' => ['Business', [
            'sends_counter' => 250_000, 'journeys' => null, 'custom_domain' => null,
            'dedicated_ip' => null, 'inbound_routes' => null, 'validation_bulk' => null,
        ], ['HUF' => 8_990, 'EUR' => 2_500, 'USD' => 2_900]],
    ];

    public function handle(Catalogue $catalogue, TenantContext $tenants, Currencies $currencies): int
    {
        $this->seedVentmailPlans(self::PLANS, $catalogue, $tenants, $currencies);
        $this->components->info('ventMail plans ready on tenant ventmail.');

        return self::SUCCESS;
    }
}

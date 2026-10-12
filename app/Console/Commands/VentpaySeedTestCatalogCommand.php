<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The test-mode catalogue (deploy-test-mode): ventMail's Free / Pro / Business,
 * every one marked TEST, with a FIXED placeholder price per currency — HUF,
 * EUR and USD each set on its own, never converted. The real prices are the
 * owner's decision (HUMAN-QUEUE); this exists so the subscription life cycle
 * can be exercised end to end before they are known.
 *
 * Idempotent: an existing plan is left exactly as it is (a published version
 * cannot change anyway). Refuses while PAYMENTS_LIVE is on — test plans have
 * no place next to real money.
 */
final class VentpaySeedTestCatalogCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:seed-test-catalog';

    /** @var string */
    protected $description = 'Seed the TEST ventMail catalogue (Free/Pro/Business, fixed HUF/EUR/USD placeholder prices)';

    /**
     * plan key => [name, mailboxes, [currency => monthly amount in minor units]]
     *
     * @var array<string, array{string, int|null, array<string, int>}>
     */
    private const PLANS = [
        'test-free' => ['TEST · Free', 1, ['HUF' => 0, 'EUR' => 0, 'USD' => 0]],
        'test-pro' => ['TEST · Pro', 10, ['HUF' => 4_990, 'EUR' => 1_290, 'USD' => 1_490]],
        'test-business' => ['TEST · Business', null, ['HUF' => 14_990, 'EUR' => 3_990, 'USD' => 4_490]],
    ];

    private const EXPONENTS = ['HUF' => 0, 'EUR' => 2, 'USD' => 2];

    public function handle(Catalogue $catalogue, TenantContext $tenants): int
    {
        if (Config::get('ventpay.live.payments') === true) {
            $this->components->error('PAYMENTS_LIVE is on: the TEST catalogue is not seeded next to real money.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->firstOrCreate(
            ['slug' => 'ventmail'],
            ['name' => 'ventMail', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF'],
        );

        $tenants->runFor($tenant->id, function () use ($catalogue): void {
            foreach (self::PLANS as $key => [$name, $mailboxes, $prices]) {
                DB::transaction(function () use ($catalogue, $key, $name, $mailboxes, $prices): void {
                    try {
                        $plan = $catalogue->createPlan('ventmail', $key, $name);
                    } catch (DuplicateCatalogEntry) {
                        $this->components->twoColumnDetail($name, 'already there');

                        return;
                    }

                    $version = $catalogue->draftVersion($plan->id);

                    foreach ($prices as $code => $minor) {
                        $currency = new Currency($code, self::EXPONENTS[$code]);
                        $catalogue->addPrice($version->id, $currency, 'month', PricingModel::Flat, Money::of($minor, $currency));
                    }

                    $catalogue->setFeature($version->id, 'mailboxes', $mailboxes);
                    $catalogue->publish($version->id);

                    $this->components->twoColumnDetail($name, 'seeded (HUF, EUR, USD)');
                });
            }
        });

        $this->components->info('TEST catalogue ready on tenant ventmail. Real prices: HUMAN-QUEUE.');

        return self::SUCCESS;
    }
}

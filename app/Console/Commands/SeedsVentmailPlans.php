<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Seeding ventMail's plans on the `ventmail` tenant: one published version per
 * plan, a fixed monthly price per currency (never converted), ventMail's own
 * feature keys. Idempotent: an existing plan is left exactly as it is.
 */
trait SeedsVentmailPlans
{
    /**
     * @param  array<string, array{string, array<string, int|null>, array<string, int>}>  $plans
     */
    private function seedVentmailPlans(array $plans, Catalogue $catalogue, TenantContext $tenants, Currencies $currencies): void
    {
        $tenant = Tenant::query()->firstOrCreate(
            ['slug' => 'ventmail'],
            ['name' => 'ventMail', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF'],
        );

        // The catalogue is shared by both worlds (owner decision, 2026-10-14);
        // test is simply the one that always exists.
        $tenants->runFor($tenant->id, function () use ($plans, $catalogue, $currencies): void {
            foreach ($plans as $key => [$name, $features, $prices]) {
                DB::transaction(function () use ($catalogue, $currencies, $key, $name, $features, $prices): void {
                    try {
                        $plan = $catalogue->createPlan('ventmail', $key, $name);
                    } catch (DuplicateCatalogEntry) {
                        $this->components->twoColumnDetail($name, 'already there');

                        return;
                    }

                    $version = $catalogue->draftVersion($plan->id);

                    foreach ($prices as $code => $minor) {
                        $currency = $currencies->get($code);
                        $catalogue->addPrice($version->id, $currency, 'month', PricingModel::Flat, Money::of($minor, $currency));
                    }

                    foreach ($features as $feature => $limit) {
                        $catalogue->setFeature($version->id, $feature, $limit);
                    }
                    $catalogue->publish($version->id);

                    $this->components->twoColumnDetail($name, 'seeded (HUF, EUR, USD)');
                });
            }
        }, Mode::Test);

    }
}

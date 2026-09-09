<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Catalog module — Products, plans, plan versions, prices, tiers, features and coupons.
 */
final class CatalogServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

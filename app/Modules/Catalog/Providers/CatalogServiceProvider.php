<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Providers;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Infrastructure\DatabaseCatalogue;
use App\Modules\Catalog\Infrastructure\DatabaseCatalogueBrowse;
use App\Modules\Catalog\Infrastructure\DatabaseCoupons;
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
        return [
            Catalogue::class => DatabaseCatalogue::class,
            Coupons::class => DatabaseCoupons::class,
            CatalogueBrowse::class => DatabaseCatalogueBrowse::class,
        ];
    }
}

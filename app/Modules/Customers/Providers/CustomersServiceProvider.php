<?php

declare(strict_types=1);

namespace App\Modules\Customers\Providers;

use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Customers\Infrastructure\DatabaseCustomerBrowse;
use App\Modules\Customers\Infrastructure\DatabaseCustomers;
use App\Modules\Customers\Infrastructure\DatabaseSearchCustomers;
use App\Providers\ModuleServiceProvider;

/**
 * Customers module — Customers, billing profiles, addresses, tax identities, payment method references.
 */
final class CustomersServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            SearchCustomers::class => DatabaseSearchCustomers::class,
            CustomerBrowse::class => DatabaseCustomerBrowse::class,
            Customers::class => DatabaseCustomers::class,
        ];
    }
}

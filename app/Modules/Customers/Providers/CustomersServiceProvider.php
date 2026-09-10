<?php

declare(strict_types=1);

namespace App\Modules\Customers\Providers;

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
        return [];
    }
}

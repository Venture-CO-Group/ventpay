<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Billing module — Billing runs, billing documents, lines and discount application.
 */
final class BillingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

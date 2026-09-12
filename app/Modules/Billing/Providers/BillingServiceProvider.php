<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Infrastructure\PhaseProrationPlanner;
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
        return [
            ProrationPlanner::class => PhaseProrationPlanner::class,
        ];
    }
}

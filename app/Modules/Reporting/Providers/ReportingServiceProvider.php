<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Providers;

use App\Modules\Reporting\Domain\Contracts\CustomerAccountReport;
use App\Modules\Reporting\Domain\Contracts\LedgerReport;
use App\Modules\Reporting\Domain\Contracts\MrrMovementReport;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\Contracts\RevenueTrendReport;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Reporting\Infrastructure\CompositeCustomerAccountReport;
use App\Modules\Reporting\Infrastructure\CompositeLedgerReport;
use App\Modules\Reporting\Infrastructure\CompositeMrrMovementReport;
use App\Modules\Reporting\Infrastructure\CompositeRevenueReport;
use App\Modules\Reporting\Infrastructure\CompositeRevenueTrendReport;
use App\Modules\Reporting\Infrastructure\CompositeSubscriptionsReport;
use App\Providers\ModuleServiceProvider;

/**
 * Reporting module — Read-only consolidated ventOS API, MRR/ARR and exports.
 */
final class ReportingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            RevenueReport::class => CompositeRevenueReport::class,
            SubscriptionsReport::class => CompositeSubscriptionsReport::class,
            LedgerReport::class => CompositeLedgerReport::class,
            MrrMovementReport::class => CompositeMrrMovementReport::class,
            RevenueTrendReport::class => CompositeRevenueTrendReport::class,
            CustomerAccountReport::class => CompositeCustomerAccountReport::class,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Billing\Providers;

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingCycleDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocumentBrowse;
use App\Modules\Billing\Infrastructure\DatabaseBillingDocuments;
use App\Modules\Billing\Infrastructure\DatabaseBillingRun;
use App\Modules\Billing\Infrastructure\DatabaseTokenPackageDocuments;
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
            BillingRun::class => DatabaseBillingRun::class,
            BillingDocumentBrowse::class => DatabaseBillingDocumentBrowse::class,
            BillingDocuments::class => DatabaseBillingDocuments::class,
            TokenPackageDocuments::class => DatabaseTokenPackageDocuments::class,
            BillingCycleDocuments::class => DatabaseBillingCycleDocuments::class,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Providers;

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
        return [];
    }
}

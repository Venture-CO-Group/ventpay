<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Dunning module — Retry schedules, campaigns and grace periods. Sends no mail itself (ventMail).
 */
final class DunningServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

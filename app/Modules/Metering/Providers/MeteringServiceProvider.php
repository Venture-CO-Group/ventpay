<?php

declare(strict_types=1);

namespace App\Modules\Metering\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Metering module — Usage recording, meters, aggregation and token consumption.
 */
final class MeteringServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

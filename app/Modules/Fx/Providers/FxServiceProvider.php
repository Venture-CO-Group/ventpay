<?php

declare(strict_types=1);

namespace App\Modules\Fx\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Fx module — MNB rate ingestion, snapshots and conversion.
 */
final class FxServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

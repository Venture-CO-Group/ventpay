<?php

declare(strict_types=1);

namespace App\Modules\Tax\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Tax module — Tax determination, OSS, reverse charge, VIES and evidence collection.
 */
final class TaxServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

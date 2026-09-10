<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Entitlements module — Plan to feature mapping, read API, cache and invalidation.
 */
final class EntitlementsServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

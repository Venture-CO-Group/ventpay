<?php

declare(strict_types=1);

namespace App\Modules\Admin\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Admin module — Admin SPA backend, connector management and audit views.
 */
final class AdminServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

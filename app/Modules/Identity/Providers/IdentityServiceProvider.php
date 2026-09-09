<?php

declare(strict_types=1);

namespace App\Modules\Identity\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Identity module — ventSSO OIDC client, service tokens and role mapping. Stores no password.
 */
final class IdentityServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

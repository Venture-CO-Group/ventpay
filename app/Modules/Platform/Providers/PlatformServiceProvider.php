<?php

declare(strict_types=1);

namespace App\Modules\Platform\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Platform module — Money value object, idempotency, audit, outbox, TenantContext and RLS plumbing.
 */
final class PlatformServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Providers;

use App\Modules\Admin\Application\RaiseAlarmNotification;
use App\Modules\Admin\Domain\Contracts\AdminExports;
use App\Modules\Admin\Domain\Contracts\AdminNotifications;
use App\Modules\Admin\Domain\Contracts\AdminSavedViews;
use App\Modules\Admin\Infrastructure\DatabaseAdminExports;
use App\Modules\Admin\Infrastructure\DatabaseAdminNotifications;
use App\Modules\Admin\Infrastructure\DatabaseAdminSavedViews;
use App\Modules\Platform\Domain\Outbox\OutboxAlarmRaised;
use App\Providers\ModuleServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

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
        return [
            AdminNotifications::class => DatabaseAdminNotifications::class,
            AdminSavedViews::class => DatabaseAdminSavedViews::class,
            AdminExports::class => DatabaseAdminExports::class,
        ];
    }

    public function boot(): void
    {
        parent::boot();

        // U3: an outbox alarm also lands in the operator's bell.
        Event::listen(OutboxAlarmRaised::class, [RaiseAlarmNotification::class, 'handle']);

        // Horizon's dashboard exposes failed job payloads, which will carry
        // customer data and gateway detail. Nobody may open it until ventSSO
        // says who they are. TODO ventSSO (M0.2): allow the operator role.
        // Note: Horizon's own middleware still lets a local environment
        // through — that is its design, and the dev stack is loopback-only.
        Gate::define('viewHorizon', fn (?Authenticatable $user = null): bool => false);
    }
}

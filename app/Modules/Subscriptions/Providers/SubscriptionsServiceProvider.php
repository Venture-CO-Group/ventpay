<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Subscriptions module — Subscription state machine, phases, scheduled changes and proration.
 */
final class SubscriptionsServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

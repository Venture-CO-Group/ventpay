<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Providers;

use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Infrastructure\DatabaseSubscriptionBrowse;
use App\Modules\Subscriptions\Infrastructure\DatabaseSubscriptions;
use App\Modules\Subscriptions\Infrastructure\Query\DatabaseSubscriptionReportQuery;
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
        return [
            SubscriptionBrowse::class => DatabaseSubscriptionBrowse::class,
            SubscriptionReportQuery::class => DatabaseSubscriptionReportQuery::class,
            Subscriptions::class => DatabaseSubscriptions::class,
        ];
    }
}

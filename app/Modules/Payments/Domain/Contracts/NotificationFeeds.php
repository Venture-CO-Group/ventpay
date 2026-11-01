<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

/**
 * The pull side of a provider's notifications, for the bound tenant's world:
 * the provider's feed when its adapter has one and can be built here, null
 * otherwise. The poller asks this, not the webhook allow-list — a tenant that
 * registered an account reads its provider's feed before any object exists.
 */
interface NotificationFeeds
{
    public function for(string $provider): ?NotificationFeed;
}

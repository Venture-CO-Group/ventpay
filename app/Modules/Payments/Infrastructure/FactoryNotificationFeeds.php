<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\NotificationFeed;
use App\Modules\Payments\Domain\Contracts\NotificationFeeds;

/**
 * Through the factory, so the live switch and the test-mode rule still decide
 * whether the adapter exists here at all.
 */
final readonly class FactoryNotificationFeeds implements NotificationFeeds
{
    public function __construct(private GatewayFactory $factory) {}

    public function for(string $provider): ?NotificationFeed
    {
        $gateway = $this->factory->make($provider);

        return $gateway instanceof NotificationFeed ? $gateway : null;
    }
}

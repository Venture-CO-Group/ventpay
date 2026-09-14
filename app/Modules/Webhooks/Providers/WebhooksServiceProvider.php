<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Providers;

use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Infrastructure\DatabaseGatewayEvents;
use App\Modules\Webhooks\Infrastructure\RoutingEventProcessor;
use App\Providers\ModuleServiceProvider;

/**
 * Webhooks module — Raw inbound events, outbound delivery, retry and dead letter.
 */
final class WebhooksServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            GatewayEvents::class => DatabaseGatewayEvents::class,
            GatewayEventProcessor::class => RoutingEventProcessor::class,
        ];
    }
}

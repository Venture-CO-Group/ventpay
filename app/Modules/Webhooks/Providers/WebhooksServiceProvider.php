<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Providers;

use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeliveryLog;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use App\Modules\Webhooks\Infrastructure\DatabaseApiRequestLog;
use App\Modules\Webhooks\Infrastructure\DatabaseGatewayEvents;
use App\Modules\Webhooks\Infrastructure\DatabaseWebhookDeadLetter;
use App\Modules\Webhooks\Infrastructure\DatabaseWebhookDeliveryLog;
use App\Modules\Webhooks\Infrastructure\DatabaseWebhookEndpoints;
use App\Modules\Webhooks\Infrastructure\DnsOutboundAddresses;
use App\Modules\Webhooks\Infrastructure\HttpWebhookProbe;
use App\Modules\Webhooks\Infrastructure\HttpWebhookSender;
use App\Modules\Webhooks\Infrastructure\RoutingEventProcessor;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;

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
            OutboundAddresses::class => DnsOutboundAddresses::class,
            WebhookEndpoints::class => DatabaseWebhookEndpoints::class,
            WebhookDeadLetter::class => DatabaseWebhookDeadLetter::class,
            WebhookSender::class => HttpWebhookSender::class,
            WebhookProbe::class => HttpWebhookProbe::class,
            GatewayEvents::class => DatabaseGatewayEvents::class,
            ApiRequestLog::class => DatabaseApiRequestLog::class,
            WebhookDeliveryLog::class => DatabaseWebhookDeliveryLog::class,
            GatewayEventProcessor::class => RoutingEventProcessor::class,
        ];
    }

    public function boot(): void
    {
        parent::boot();

        $this->fanOutToEndpoints();
    }

    /**
     * Every relayed event is offered to the tenant's endpoints.
     *
     * Offered, not sent: this only writes a delivery row per interested
     * endpoint, and the sweep does the HTTP. A send here would put a
     * consumer's response time inside whatever raised the event — a
     * subscription change would wait for somebody else's server.
     *
     * The relay dispatches inside the event's own tenant, so the endpoints
     * this finds are that tenant's and no one else's.
     */
    private function fanOutToEndpoints(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->tenantId === null || $event->id === null) {
                // Without an id there is nothing for the consumer to
                // deduplicate on, and "be idempotent" stops being advice
                // anybody can follow. Without a tenant there is nobody to
                // deliver to.
                return;
            }

            if (! in_array($event->name, (array) Config::get('ventpay.webhooks.deliverable', []), true)) {
                // An allow-list, not everything the outbox carries. The outbox
                // is also the system's internal nervous system — alarms,
                // bookkeeping triggers — and a consumer app has no business
                // receiving those, nor we any business promising them.
                return;
            }

            $this->app->make(WebhookSender::class)->fanOut($event->name, $event->payload, $event->id);
        });
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Providers;

use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Infrastructure\DatabaseEntitlements;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

/**
 * Entitlements module — Plan to feature mapping, read API, cache and invalidation.
 */
final class EntitlementsServiceProvider extends ModuleServiceProvider
{
    public function boot(): void
    {
        parent::boot();

        $this->invalidateOnChange();
    }

    /**
     * Specifikáció 15.3: a cache invalidálása, nem a lejárata.
     *
     * A customer who has just paid must not wait out a TTL to get their
     * product back — that is the moment they are most likely to be watching.
     * So the events that can change an entitlement drop the cached answer, and
     * the TTL is only a backstop for anything nobody thought of.
     */
    private function invalidateOnChange(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->tenantId === null) {
                return;
            }

            $customerId = $event->payload['customer_id'] ?? null;

            if (! is_string($customerId)) {
                return;
            }

            $changes = [
                'subscription.created', 'subscription.changed', 'subscription.changed_now',
                'subscription.schedule_applied', 'payment.succeeded', 'payment.failed',
                'dunning.recovered', 'dunning.exhausted', 'dunning.stopped',
            ];

            if (! in_array($event->name, $changes, true)) {
                return;
            }

            $this->app->make(Entitlements::class)->forget($customerId);
        });
    }

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            Entitlements::class => DatabaseEntitlements::class,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Providers;

use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Infrastructure\DatabaseEntitlements;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Throwable;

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
                // Without a customer there is nothing to forget. This used to
                // be the whole bug: `subscription.changed` carried only a
                // subscription id, so every state change returned here and the
                // cache kept serving the old, wider entitlement until the TTL
                // ran out.
                return;
            }

            // By PREFIX, not by a list of names. The list was wrong in both
            // directions: it missed `subscription.canceled` — the one event
            // that takes access away — and it carried two names that are audit
            // actions and never reach the outbox at all. A list of event names
            // maintained in another module's consumer is a list that goes
            // stale the first time somebody adds a state.
            //
            // Over-matching is cheap here: forgetting a cache entry that did
            // not need forgetting costs one recomputation. Under-matching
            // costs a cancelled customer keeping the product.
            $affects = str_starts_with($event->name, 'subscription.')
                || str_starts_with($event->name, 'dunning.')
                || in_array($event->name, ['payment.succeeded', 'payment.failed', 'payment.refunded'], true);

            if (! $affects) {
                return;
            }

            $entitlements = $this->app->make(Entitlements::class);
            $entitlements->forget($customerId);

            // And worked out again, now. The snapshot — and with it
            // `entitlement.changed` — is written when the entitlement is
            // computed, and until v1.2.1 that was only ever on a READ: an app
            // that relies on the webhook (ventMail, which cannot read yet)
            // never heard that its customer subscribed or left. An unchanged
            // result writes nothing, so a repeat delivery stays silent.
            //
            // NEVER THROWS, unlike the invalidation above (security review,
            // v1.2.1): the relay stops at the first listener that throws, and
            // the webhook fan-out boots after this module — a recomputation
            // that keeps failing would hold back `subscription.canceled` for
            // every family app (the PR #102 lesson, DunningServiceProvider).
            // The next read computes it anyway; the cache is already gone.
            // In a savepoint: the relay may be inside a transaction, and a
            // statement that failed in PostgreSQL aborts all of it — caught
            // without one, every listener after this would find the
            // connection poisoned.
            try {
                $this->app->make(TenantContext::class)->runFor(
                    $event->tenantId,
                    fn () => $this->app->make('db')->connection()->transaction(
                        fn () => $entitlements->record($customerId),
                    ),
                    $event->mode ?? $this->app->make(TenantContext::class)->mode(),
                );
            } catch (Throwable $e) {
                Log::warning('An entitlement could not be recomputed after a change; the next read will.', [
                    'event' => $event->name,
                    'customer_id' => $customerId,
                    'exception' => $e::class,
                ]);
            }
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

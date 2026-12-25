<?php

declare(strict_types=1);

namespace App\Modules\Customers\Providers;

use App\Modules\Customers\Application\SyncCustomerSearchDocument;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Customers\Domain\Contracts\SearchCustomers;
use App\Modules\Customers\Infrastructure\DatabaseCustomerBrowse;
use App\Modules\Customers\Infrastructure\DatabaseCustomers;
use App\Modules\Customers\Infrastructure\DatabaseSearchCustomers;
use App\Modules\Customers\Infrastructure\Search\MeilisearchCustomerIndex;
use App\Modules\Customers\Infrastructure\Search\MeilisearchSearchCustomers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Providers\ModuleServiceProvider;
use Illuminate\Support\Facades\Event;

/**
 * Customers module — Customers, billing profiles, addresses, tax identities, payment method references.
 */
final class CustomersServiceProvider extends ModuleServiceProvider
{
    /**
     * The events after which a customer's search document is out of date: the
     * customer appeared or was forgotten, a card was stored or detached. Each
     * carries `customer_id` and nothing else the index needs.
     */
    private const SEARCH_EVENTS = ['customer.created', 'customer.forgotten', 'payment_method.stored', 'payment_method.detached'];

    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            // Overridden in register(): which implementation answers is the
            // search driver's choice (ventpay.search.driver).
            SearchCustomers::class => DatabaseSearchCustomers::class,
            CustomerSearchIndex::class => MeilisearchCustomerIndex::class,
            CustomerBrowse::class => DatabaseCustomerBrowse::class,
            Customers::class => DatabaseCustomers::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        // Postgres unless Meilisearch is selected AND configured (M7.1). Chosen
        // when the contract is first resolved, from configuration only.
        $this->app->scoped(SearchCustomers::class, fn ($app): SearchCustomers => $app->make(CustomerSearchIndex::class)->enabled()
            ? $app->make(MeilisearchSearchCustomers::class)
            : $app->make(DatabaseSearchCustomers::class));
    }

    public function boot(): void
    {
        parent::boot();

        $this->syncSearchIndexFromTheOutbox();
    }

    /**
     * M7.1: the index follows the outbox, never the request. Listening costs
     * nothing when Meilisearch is off — the index says so, and the listener
     * returns before queueing anything.
     */
    private function syncSearchIndexFromTheOutbox(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if (! in_array($event->name, self::SEARCH_EVENTS, true) || $event->tenantId === null) {
                return;
            }

            $customerId = $event->payload['customer_id'] ?? null;

            if (! is_string($customerId) || ! $this->app->make(CustomerSearchIndex::class)->enabled()) {
                return;
            }

            SyncCustomerSearchDocument::dispatch(
                $event->tenantId,
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
                $customerId,
            );
        });
    }
}

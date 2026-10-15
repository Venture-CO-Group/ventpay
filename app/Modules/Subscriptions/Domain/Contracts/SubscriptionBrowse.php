<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Contracts;

use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Subscriptions\Domain\SubscriptionEvent;
use App\Modules\Subscriptions\Domain\SubscriptionPage;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;

/**
 * Reading the subscription base, a page at a time (specifikáció 20.1).
 *
 * SEPARATE FROM `Subscriptions`, and the separation is the same one
 * `TenantDirectory` makes against `Tenants`. That contract is injected into
 * the billing run, the proration planner and the entitlement resolver — every
 * one of them working on ONE subscription it was handed. Adding "list them
 * all" there would give each of those the ability to walk the whole base,
 * which none of them has any business doing.
 *
 * READ-ONLY, and it will stay that way. A browse that can write is a browse
 * that will, and the first time it does the list will be showing the state it
 * caused.
 */
interface SubscriptionBrowse
{
    /**
     * @param  string|null  $cursor  where the previous page ended
     * @param  SubscriptionState|null  $state  narrow to one state, or all of them
     */
    public function page(?string $cursor = null, int $limit = 25, ?SubscriptionState $state = null, ListFilter $filter = new ListFilter): SubscriptionPage;

    /** Null for anything that is not this tenant's subscription, a non-id included. */
    public function detail(string $subscriptionId): ?SubscriptionRef;

    /**
     * The lifecycle, newest last — what the drawer's timeline reads.
     *
     * @return list<SubscriptionEvent>
     */
    public function events(string $subscriptionId): array;
}

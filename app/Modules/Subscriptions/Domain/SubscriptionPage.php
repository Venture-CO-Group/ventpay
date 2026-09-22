<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

/**
 * One page of subscriptions, and where the next one starts.
 *
 * A CURSOR, never an offset (`.claude/rules/api.md`). An offset page shifts
 * under its reader: a subscription created while somebody is on page two
 * pushes one row from page two onto page three, and it is never seen. For a
 * list whose purpose is that somebody notices a subscription, a row that can
 * silently fall between pages is the one failure that matters.
 */
final readonly class SubscriptionPage
{
    /**
     * @param  list<SubscriptionRef>  $subscriptions
     * @param  string|null  $nextCursor  null when this is the last page
     */
    public function __construct(
        public array $subscriptions,
        public ?string $nextCursor = null,
    ) {}
}

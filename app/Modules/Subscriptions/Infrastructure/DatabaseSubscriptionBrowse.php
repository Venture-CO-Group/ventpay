<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\SubscriptionEvent;
use App\Modules\Subscriptions\Domain\SubscriptionPage;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The subscription base, a page at a time.
 *
 * KEYSET, NOT OFFSET. The cursor is the last row's `(created_at, id)`, and
 * the next page asks for rows after it — so a subscription created while
 * somebody is reading page two does not push a row off it unseen. `offset`
 * would be one line shorter and would lose rows, silently, in exactly the
 * list whose purpose is that somebody notices one.
 *
 * `created_at` ALONE IS NOT A KEY. Two subscriptions created in the same
 * microsecond — a batch import, a test fixture, a retry — would make the
 * comparison ambiguous and the page would either repeat a row or skip one.
 * The id breaks the tie, and the index has to carry both or this reads the
 * whole table to find the page.
 *
 * NO TENANT PREDICATE, and that is deliberate: this runs on the application
 * connection, where row level security applies and `ventpay_app` is neither a
 * superuser nor `BYPASSRLS`. The owner-side readers in the Admin module write
 * the predicate out by hand because THEY may run where the policy does not
 * apply; this one may not.
 */
final readonly class DatabaseSubscriptionBrowse implements SubscriptionBrowse
{
    public function __construct(private DatabaseManager $database) {}

    public function page(?string $cursor = null, int $limit = 25, ?SubscriptionState $state = null, ListFilter $filter = new ListFilter): SubscriptionPage
    {
        // Bounded, because the caller is a URL. Without a ceiling one request
        // asks for the whole base on a database the payment path shares
        // (specifikáció 22).
        $limit = max(1, min($limit, 100));

        $query = $this->database->connection()->table('subscriptions')
            ->orderBy('created_at')
            ->orderBy('id')
            // ONE MORE than asked for. That extra row is how the page knows
            // whether there is a next one without a second count query — and
            // a count would be wrong anyway the moment somebody subscribes
            // between the two statements.
            ->limit($limit + 1);

        if ($state !== null) {
            $query->where('state', $state->value);
        }

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        if ($filter->currency !== null) {
            $query->where('currency', $filter->currency);
        }

        // THE CURSOR IS PLATFORM'S. Three review rounds went into getting
        // its decoder right; it lives in `Platform\Domain\Paging` now so the
        // other admin lists do not each re-derive it. A malformed token is
        // null, and null starts from the beginning.
        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();

        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);

        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new SubscriptionPage(
            subscriptions: array_map(fn (object $row): SubscriptionRef => $this->toRef($row), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function detail(string $subscriptionId): ?SubscriptionRef
    {
        if (! Str::isUuid($subscriptionId)) {
            return null;
        }

        $row = $this->database->connection()->table('subscriptions')->where('id', $subscriptionId)->first();

        return $row === null ? null : $this->toRef($row);
    }

    public function events(string $subscriptionId): array
    {
        if (! Str::isUuid($subscriptionId)) {
            return [];
        }

        return $this->database->connection()->table('subscription_events')
            ->where('subscription_id', $subscriptionId)
            ->orderBy('occurred_at')->orderBy('sequence')
            ->limit(100)->get()
            ->map(fn (object $row): SubscriptionEvent => new SubscriptionEvent(
                id: (string) $row->id,
                from: $row->from_state === null ? null : SubscriptionState::from((string) $row->from_state),
                to: SubscriptionState::from((string) $row->to_state),
                reason: (string) $row->reason_code,
                occurredAt: Carbon::parse((string) $row->occurred_at),
            ))->all();
    }

    private function toRef(object $row): SubscriptionRef
    {
        return new SubscriptionRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            planVersionId: (string) $row->plan_version_id,
            state: SubscriptionState::from((string) $row->state),
            currency: (string) $row->currency,
            billingInterval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            anchorAt: Carbon::parse((string) $row->anchor_at),
            previousPeriodStart: $row->previous_period_start === null
                ? null
                : Carbon::parse((string) $row->previous_period_start),
            currentPeriodStart: Carbon::parse((string) $row->current_period_start),
            currentPeriodEnd: Carbon::parse((string) $row->current_period_end),
            trialEnd: $row->trial_end === null ? null : Carbon::parse((string) $row->trial_end),
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
            endedAt: $row->ended_at === null ? null : Carbon::parse((string) $row->ended_at),
            billedThrough: $row->billed_through === null ? null : Carbon::parse((string) $row->billed_through),
        );
    }
}

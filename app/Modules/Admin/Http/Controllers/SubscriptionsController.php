<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionBrowse;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The subscription base (specifikáció 20.1), and the money rail's home.
 *
 * THE RAIL'S STATE IS THE SUBSCRIPTION'S STATE, and this is where that is
 * kept true: the screen sends `state` straight off `SubscriptionRef` and the
 * component maps it to a colour and a position. Nothing in between decides
 * what a subscription is. A rail computed from "is it past due AND has it
 * been more than N days" would be a second source of truth for the one thing
 * somebody opened this screen to learn.
 *
 * CURSOR PAGING, never offset (`.claude/rules/api.md`). A subscription
 * created while somebody reads page two would push a row off it unseen — and
 * an unseen row is the failure this list exists to prevent.
 */
final class SubscriptionsController
{
    public function __invoke(Request $request, AdminScope $scope, SubscriptionBrowse $browse): Response
    {
        $tenantId = session(AdminScope::SESSION_KEY);

        $known = array_map(fn ($tenant): string => $tenant->id, $scope->selectableTenants());

        if (! is_string($tenantId) || ! in_array($tenantId, $known, true)) {
            // The same refusal the dashboard makes, for the same reason:
            // without a tenant every read returns nothing, and a list that
            // renders "no subscriptions" when it simply does not know whose
            // subscriptions to show is worse than an empty screen.
            return Inertia::render('Subscriptions', ['tenant' => null, 'subscriptions' => []]);
        }

        $state = $this->state($request->query('state'));

        $page = $scope->forTenant(
            $tenantId,
            fn () => $browse->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: $this->limit($request->query('limit')),
                state: $state,
            ),
        );

        return Inertia::render('Subscriptions', [
            'tenant' => $tenantId,
            'state' => $state?->value,
            'subscriptions' => array_map(
                fn (SubscriptionRef $ref): array => [
                    'id' => $ref->id,
                    // NO CUSTOMER ID. The first version shipped one and no
                    // screen rendered it — an identifier sitting in the page's
                    // props, readable by anything that can read the page, for
                    // nothing. It goes back in the day a screen links to a
                    // customer, not before.
                    // The rail reads this and nothing else.
                    'state' => $ref->state->value,
                    'currency' => $ref->currency,
                    // STRUCTURE, NOT A SENTENCE. The first version sent
                    // `'1 month'` — English, assembled on the server, shipped
                    // to a screen localised into six languages. The count and
                    // the unit go separately and the dictionary makes the word,
                    // plural rules included.
                    'intervalCount' => $ref->intervalCount,
                    'intervalUnit' => $ref->billingInterval,
                    'periodEnd' => $ref->currentPeriodEnd->toDateString(),
                    // Two facts a list has to separate: a subscription set to
                    // end at period end is still active today, and one that
                    // has ended is not. Collapsing them into the state would
                    // lose the difference a person is scanning for.
                    'cancelAtPeriodEnd' => $ref->cancelAtPeriodEnd,
                    'endedAt' => $ref->endedAt?->toDateString(),
                ],
                $page->subscriptions,
            ),
            'nextCursor' => $page->nextCursor,
        ]);
    }

    /**
     * A page size, and the reason the contract's ceiling is not decoration.
     *
     * `SubscriptionBrowse` clamps to 100 and its comment says "bounded,
     * because the caller is a URL" — WHICH WAS NOT TRUE while no caller ever
     * passed one: the ceiling defended nothing and nothing measured it. Either
     * the sentence goes or the parameter arrives; the parameter is the useful
     * half, because a list screen does want a page size, and now the clamp is
     * on the real path rather than aspirational.
     *
     * A garbage value is the default, for the same reason a garbage `state`
     * is: a mistyped URL is not an error worth a screen somebody cannot open.
     */
    private function limit(mixed $wanted): int
    {
        // An INTEGER, not "numeric": `is_numeric` admits `1e999`, which
        // casts to 0 and was then floored to a one-row page — a typo that
        // quietly turned the list into a trickle. A whole number or the
        // default; the contract clamps whichever arrives.
        $limit = is_string($wanted) ? filter_var($wanted, FILTER_VALIDATE_INT) : false;

        return $limit === false ? 25 : $limit;
    }

    /**
     * A state to filter by, or none — and never an error.
     *
     * An unknown value in a query string is a stale bookmark or a typed URL,
     * not an attack and not a bug. Falling back to "all of them" shows more
     * than asked for, which is the harmless direction; refusing would turn a
     * mistyped link into a screen somebody cannot open.
     */
    private function state(mixed $wanted): ?SubscriptionState
    {
        return is_string($wanted) ? SubscriptionState::tryFrom($wanted) : null;
    }
}

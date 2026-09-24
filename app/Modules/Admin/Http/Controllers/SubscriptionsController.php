<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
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
    public function __invoke(Request $request, AdminScope $scope, SubscriptionBrowse $browse, DunningBrowse $dunning): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            // The same refusal the dashboard makes, for the same reason:
            // without a tenant every read returns nothing, and a list that
            // renders "no subscriptions" when it simply does not know whose
            // subscriptions to show is worse than an empty screen.
            return Inertia::render('Subscriptions', ['tenant' => null, 'subscriptions' => []]);
        }

        $state = $this->state($request->query('state'));

        [$page, $steps] = $scope->forTenant(
            $tenantId,
            function () use ($browse, $dunning, $request, $state): array {
                $page = $browse->page(
                    cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                    limit: PageSize::from($request->query('limit')),
                    state: $state,
                );

                // The rail's pulse step — M5.1b's open item, sourced at last:
                // how many times the provider has answered in the OPEN process.
                return [$page, $dunning->openStepsFor(array_map(fn (SubscriptionRef $r): string => $r->id, $page->subscriptions))];
            },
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
                    // Null when no dunning is open — the rail must not pulse
                    // for one that is over — and null unless past due: the
                    // pulse exists only there (spec 20.2), and this list is
                    // readonly-visible, so the collection count goes out only
                    // where the rail needs it. A deliberate exposure, not an
                    // accident: an integer 0–N, no amount, no customer.
                    'dunningStep' => $ref->state === SubscriptionState::PastDue ? ($steps[$ref->id] ?? null) : null,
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

<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Support;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PlanAllowList;
use App\Modules\Identity\Domain\PlanNotAllowed;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Which subscription a /v1 caller may reach by id — one answer for every
 * endpoint that takes a subscription id (the preview and the change, and
 * since Vemoa M3.4 the read, the cancellation and the resume), so a guard
 * added to one cannot be missing from another.
 */
final readonly class SubscriptionAccess
{
    public function __construct(
        private Subscriptions $subscriptions,
        private Catalogue $catalogue,
        private ServiceClients $serviceClients,
        private Customers $customers,
    ) {}

    /**
     * The caller's plan allow-list, resolved ONCE per request (SHOULD #7 /
     * comment fix, wizard packet 1 review): the current-plan and the
     * target-plan check both need it, and asking `ServiceClients` twice
     * answered the same question twice. Null: no allow-list (every plan).
     *
     * @return list<string>|null
     */
    public function allowListFor(Request $request): ?array
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            return null;
        }

        return $this->serviceClients->find($identity->clientId)->planAllowList;
    }

    /**
     * Through the contract, not a query of another module's table: "no such
     * subscription in this tenant" is the answer the service already gives,
     * and row level security is what makes it true.
     *
     * B2 (wizard packet 1 review): a restricted service client whose
     * CURRENT plan — not the one it is asking to move onto — is outside its
     * allow-list gets the exact same 404 a foreign subscription gets. It
     * must not learn, through a different status code, that a subscription
     * exists on a plan it may not see: 403 would confirm that, a 404 does
     * not.
     *
     * S-b (security review, PR #97): a prefixed client WITHOUT an
     * allow-list still must not reach another app's customer's subscription
     * by id — `plan_allow_list` and `customer_ref_prefix` are independent
     * guards, and these endpoints take a subscription id directly, never a
     * `customer_ref`, so `findByExternalRef()`'s own filter never runs for
     * them. `Customers::visibleToCaller()` is the id-based mirror that does
     * — and since Vemoa M3.4 it also hides everything from a client with no
     * prefix pinned.
     *
     * @param  list<string>|null  $allowList
     */
    public function visible(?array $allowList, string $subscriptionId): SubscriptionRef
    {
        if (! Str::isUuid($subscriptionId)) {
            // Before the query. Postgres rejects a malformed uuid with a
            // QueryException, which reaches the caller as a 500 and puts the
            // statement — bindings interpolated — into the log. "No such
            // subscription" is the honest answer, and it is the same one a
            // valid id belonging to another tenant gets, so the 404 says
            // nothing about what exists elsewhere.
            abort(404);
        }

        try {
            $subscription = $this->subscriptions->find($subscriptionId);
        } catch (InvalidArgumentException) {
            abort(404);
        }

        if (! $this->customers->visibleToCaller($subscription->customerId)) {
            abort(404);
        }

        if (! $this->planAllowedById($allowList, $subscription->planVersionId)) {
            abort(404);
        }

        return $subscription;
    }

    /**
     * ADR 0003 §2 step 3: a service client with a configured plan
     * allow-list may not preview or apply a change onto a plan outside it —
     * checked before either does any work, so a refusal never follows a
     * written change.
     *
     * Throws `Identity\Domain\PlanNotAllowed` (SHOULD #7, wizard packet 1
     * review), rendered as a 403 problem by `ProblemRenderer`. This is the
     * TARGET plan, unlike `visible()`'s current-plan check, and a 403 here
     * is right: the caller already knows the subscription exists (it just
     * read it), so refusing the move confirms nothing new.
     *
     * @param  list<string>|null  $allowList
     */
    public function assertPlanAllowed(?array $allowList, string $planVersionId): void
    {
        if (! $this->planAllowedById($allowList, $planVersionId)) {
            throw PlanNotAllowed::create();
        }
    }

    /**
     * `null` always passes — the caller holds no allow-list.
     *
     * @param  list<string>|null  $allowList
     */
    private function planAllowedById(?array $allowList, string $planVersionId): bool
    {
        if ($allowList === null) {
            return true;
        }

        $planId = $this->catalogue->version($planVersionId)->planId;

        return PlanAllowList::allows($allowList, $planId);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PlanAllowList;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The entitlement contract (specifikáció 15.3).
 *
 * One endpoint, answering by the reference the consuming app already has, and
 * returning the snapshot it caches. The ETag goes out as a header as well as
 * in the body: the header is what makes a conditional request cheap, the body
 * is what the app stores so it can keep working while ventPay is unreachable.
 */
final class EntitlementController
{
    public function __construct(
        private readonly Entitlements $entitlements,
        private readonly ServiceClients $serviceClients,
    ) {}

    /**
     * TODO ventSSO: bind `customer_ref` to the caller for END-USER tokens.
     *
     * Specifikáció 18 requires it, and today it is not reachable: RequireScope
     * refuses anything that is not a service client, so every caller here is a
     * family application acting for the whole tenant — which is the intent.
     * The moment ventSSO end-user tokens are accepted, this endpoint hands any
     * signed-in user every other customer's plan and limits unless the
     * reference is checked against the token's own customer.
     */
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
        ]);

        $snapshot = $this->entitlements->forExternalRef($validated['customer_ref']);

        if ($snapshot === null || ! $this->planAllowed($request, $snapshot->planId)) {
            // No such customer, which is different from a customer with
            // nothing: the second is an entitlement of `revoked`, and a
            // consuming app must be able to tell them apart — one is a
            // configuration mistake on their side, the other is a customer who
            // stopped paying.
            //
            // A customer on a plan OUTSIDE the caller's allow-list gets the
            // exact same answer (NIT, wizard packet 1 review): a 403 here
            // would confirm that the customer exists, just on another app's
            // plan — which is precisely what ADR 0003 §2 step 3 exists to
            // keep one family app from learning about another.
            return Problem::response(
                status: 404,
                type: 'customer-not-found',
                title: 'No customer carries that reference.',
                detail: 'The customer_ref is unknown in this tenant.',
            );
        }

        $etag = '"'.$snapshot->etag.'"';

        // The conditional request, answered. Without this the ETag was a
        // header that cost a round trip and saved nothing — the comment on the
        // route claimed otherwise, which is worse than not having it.
        if ($this->matches($request->header('If-None-Match'), $etag)) {
            return (new JsonResponse(null, 304))->setEtag($snapshot->etag);
        }

        $response = response()->json($snapshot->jsonSerialize());

        // Quoted, per RFC 9110. An unquoted ETag is silently ignored by some
        // caches, which turns a conditional request into a full one and the
        // saving into nothing.
        $response->headers->set('ETag', $etag);

        return $response;
    }

    /**
     * Whether the caller already holds this exact snapshot.
     *
     * A list, because RFC 9110 allows several — and `*` means "any", which for
     * a resource that exists is a match. Weak validators are not produced
     * here, so a `W/` prefix would be somebody else's rewrite and is compared
     * as-is rather than guessed at.
     */
    private function matches(?string $header, string $etag): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }

        if (trim($header) === '*') {
            return true;
        }

        foreach (explode(',', $header) as $candidate) {
            if (trim($candidate) === $etag) {
                return true;
            }
        }

        return false;
    }

    /**
     * ADR 0003 §2 step 3 / B1 (wizard packet 1 review): a service client may
     * READ plan info only for a plan it is on the (id-based) allow-list for
     * — otherwise one app could learn, through this very endpoint, which
     * plan another app sold the same tenant's customer. `null` plan (no
     * subscription at all) carries nothing to refuse, so it always passes.
     *
     * A `bool`, not a `Problem` (NIT): the caller answers with 404
     * either way, through the SAME response `show()` already builds for an
     * unknown customer, so there is nothing of a 403 problem to build here.
     */
    private function planAllowed(Request $request, ?string $planId): bool
    {
        if ($planId === null) {
            return true;
        }

        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            return true;
        }

        $allowList = $this->serviceClients->find($identity->clientId)->planAllowList;

        return PlanAllowList::allows($allowList, $planId);
    }
}

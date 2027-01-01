<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\PlanAllowList;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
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
        private readonly Catalogue $catalogue,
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
            // UTF-8 without NUL: the database refuses anything else, as a 500.
            'customer_ref' => ['required', 'string', 'max:255', 'regex:/^[^\x00]*\z/u'],
            // `required` once present: an empty `product=` must not silently
            // answer with whichever product wins.
            // The catalogue's own key shape (`PlanController`), which also
            // keeps bytes that are not UTF-8 away from the database. `\z`,
            // not `$`: `$` lets a trailing newline through.
            'product' => ['sometimes', 'required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+\z/'],
        ]);

        $product = $validated['product'] ?? null;
        $allowList = $this->allowList($request);

        // Decided from the product alone, before the customer is looked at: a
        // listed client gets one answer about another app's product whether
        // or not this customer holds it (or exists).
        $snapshot = match (true) {
            $product === null => $this->entitlements->forExternalRef($validated['customer_ref']),
            $this->productBound($request, $product) && $this->productAllowed($allowList, $product) => $this->entitlements->forProduct($validated['customer_ref'], $product),
            default => null,
        };

        // `null` plan (no subscription at all) carries nothing to refuse.
        if ($snapshot === null || ($snapshot->planId !== null && ! PlanAllowList::allows($allowList, $snapshot->planId))) {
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
     * The caller's plan allow-list (ADR 0003 §2 step 3 / B1, wizard packet 1
     * review): a service client may READ plan info only for a plan on its
     * (id-based) list — otherwise one app could learn, through this very
     * endpoint, which plan another app sold the same tenant's customer.
     *
     * @return list<string>|null null: every plan
     */
    private function allowList(Request $request): ?array
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        return $identity instanceof ServiceIdentity
            ? $this->serviceClients->find($identity->clientId)->planAllowList
            : null;
    }

    /**
     * A client bound to one product (`consumes_product`) asks about that
     * product only, whatever its plan list says: a foreign plan id put on the
     * list by mistake must not open another app's plan and limits to it.
     */
    private function productBound(Request $request, string $product): bool
    {
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        return ! $identity instanceof ServiceIdentity
            || $identity->tokenProduct === null
            || $identity->tokenProduct === $product;
    }

    /**
     * A listed client may ask about a product only if its list names a
     * published plan of that product.
     *
     * @param  list<string>|null  $allowList  plan ids
     */
    private function productAllowed(?array $allowList, string $product): bool
    {
        if ($allowList === null) {
            return true;
        }

        $versions = [];

        foreach ($allowList as $planId) {
            $versions[] = $this->catalogue->currentVersion($planId)?->id;
        }

        return in_array($product, $this->catalogue->productKeysOf(array_values(array_filter($versions))), true);
    }
}

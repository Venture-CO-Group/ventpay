<?php

declare(strict_types=1);

namespace App\Modules\Entitlements\Http\Controllers;

use App\Modules\Entitlements\Domain\Contracts\Entitlements;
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
    public function __construct(private readonly Entitlements $entitlements) {}

    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
        ]);

        $snapshot = $this->entitlements->forExternalRef($validated['customer_ref']);

        if ($snapshot === null) {
            // No such customer, which is different from a customer with
            // nothing: the second is an entitlement of `revoked`, and a
            // consuming app must be able to tell them apart — one is a
            // configuration mistake on their side, the other is a customer who
            // stopped paying.
            return Problem::response(
                status: 404,
                type: 'customer-not-found',
                title: 'No customer carries that reference.',
                detail: 'The customer_ref is unknown in this tenant.',
            );
        }

        $response = response()->json($snapshot->jsonSerialize());

        // Quoted, per RFC 9110. An unquoted ETag is silently ignored by some
        // caches, which turns a conditional request into a full one and the
        // saving into nothing.
        $response->headers->set('ETag', '"'.$snapshot->etag.'"');

        return $response;
    }
}

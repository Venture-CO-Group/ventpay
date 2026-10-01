<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use App\Modules\Platform\Domain\Problem\Forbidden;
use RuntimeException;

/**
 * A service client with a configured `plan_allow_list` asked about a plan
 * outside it (ADR 0003 §2 step 3) — a plan-version read, or a subscription
 * change onto that plan.
 *
 * Replaces the identical `refusePlanNotAllowed()`/`Problem::response(403,
 * 'plan-not-allowed', …)` copied across `PlanVersionController` and
 * `SubscriptionPreviewController` (SHOULD #7, wizard packet 1 review): one
 * exception, rendered once by `ProblemRenderer` through the `Forbidden`
 * marker, the same shape `Conflict` and `Unprocessable` already use. No
 * controller builds this response by hand any more, and no HTTP-layer file
 * imports the Problem response builder for this one case.
 *
 * NOT used where the caller's CURRENT plan — not the one it is asking to
 * read or move to — is the one outside the list: that case answers 404, the
 * same as a foreign resource, so as not to confirm that the resource exists
 * on a plan the caller may not see (B2 / NIT, wizard packet 1 review).
 */
final class PlanNotAllowed extends RuntimeException implements Forbidden
{
    public static function create(): self
    {
        return new self('This service client may not access that plan.');
    }

    public function problemType(): string
    {
        return 'plan-not-allowed';
    }
}

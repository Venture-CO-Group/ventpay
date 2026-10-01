<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Problem;

/**
 * A domain exception that means "understood, and not for you" — 403, not
 * 404: the caller is authenticated and the resource exists, but a rule
 * outside "does this exist" says no (SHOULD #7, wizard packet 1 review).
 *
 * A marker rather than a base class, the same shape as `Conflict` and
 * `Unprocessable`: it lives in Platform so the direction of the dependency
 * stays right, and the renderer answers every module's refusal of this kind
 * without importing any of them.
 *
 * Distinct from `Authorization\NotAllowed`, which the renderer already maps
 * to 403 on its own: `NotAllowed` is "you hold no role for this at all";
 * `Forbidden` is a module's own domain rule — `Identity\Domain\PlanNotAllowed`
 * is the first of these — that happens to answer the same status.
 */
interface Forbidden
{
    /** A stable, machine-readable slug for the problem type. */
    public function problemType(): string;
}

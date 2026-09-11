<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Problem;

/**
 * A domain exception that means "not in this state".
 *
 * A marker rather than a base class, and it lives in Platform so the direction
 * of the dependency stays right: modules know the kernel, the kernel does not
 * know the modules. Without it the renderer would have to import every
 * module's exceptions, and a published plan version would come back as a 500 —
 * which tells the caller to retry, when retrying can never work.
 */
interface Conflict
{
    /** A stable, machine-readable slug for the problem type. */
    public function problemType(): string;
}

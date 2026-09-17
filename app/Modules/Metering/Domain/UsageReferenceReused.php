<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * The same report reference, for something else.
 *
 * A repeated report is normal — the reporter is somebody else's service and
 * everything out there retries — and returning the existing record is the
 * right answer to it. The same reference for a DIFFERENT subscription or a
 * different quantity is not a repeat, it is a caller mistake, and swallowing
 * it as idempotency hides it for ever: a product that reuses one reference for
 * every batch would be billed for exactly one, and the first invoice anybody
 * questions would be a quarter late.
 */
final class UsageReferenceReused extends RuntimeException implements Conflict
{
    public function __construct(public readonly string $reference, string $because)
    {
        parent::__construct("The usage reference has already been used for {$because}.");
    }

    public function problemType(): string
    {
        return 'usage-reference-reused';
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Two `register()` calls in the same tenant naming the same
 * `customer_ref_prefix` (SHOULD #4, wizard packet 1 review).
 *
 * The partial unique index on `(tenant_id, customer_ref_prefix)` is what
 * actually stops it; this is the sentence a caller gets instead of a
 * constraint name, distinguished from `ServiceClientAlreadyRegistered` so a
 * caller can tell "that name is taken" from "that prefix is taken" apart.
 *
 * The message never echoes the prefix back, the same reason
 * `DatabaseServiceClients::assertValidPrefix()`'s own refusal does not: it
 * travels to the log and to `failed_jobs`.
 */
final class CustomerRefPrefixTaken extends RuntimeException implements Conflict
{
    public static function create(): self
    {
        return new self('That customer_ref prefix is already claimed by another service client in this tenant.');
    }

    public function problemType(): string
    {
        return 'customer-ref-prefix-taken';
    }
}

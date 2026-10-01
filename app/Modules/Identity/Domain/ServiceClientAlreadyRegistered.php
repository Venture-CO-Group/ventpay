<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Two `register()` calls for the same `client_id` in the same tenant.
 *
 * The unique constraint on `(tenant_id, client_id)` is what actually stops
 * it; this is the sentence a caller gets instead of a constraint name.
 */
final class ServiceClientAlreadyRegistered extends RuntimeException implements Conflict
{
    public static function clientId(string $clientId): self
    {
        return new self("A service client named '{$clientId}' is already registered in this tenant.");
    }

    public function problemType(): string
    {
        return 'service-client-already-registered';
    }
}

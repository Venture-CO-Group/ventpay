<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use Illuminate\Support\Carbon;

/**
 * A family application's permission row, as the rest of the system refers to
 * it — the credential itself lives in ventSSO (`Infrastructure/Eloquent/ServiceClient`
 * is this module's own storage shape; this is what crosses the module
 * boundary).
 */
final readonly class ServiceClientRef
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $planAllowList  null means every published
     *                                            plan — see `PlanAllowList`
     */
    public function __construct(
        public string $clientId,
        public string $name,
        public array $scopes,
        public ?string $customerRefPrefix,
        public ?array $planAllowList,
        public CredentialStatus $credentialStatus,
        public ?Carbon $revokedAt = null,
    ) {}

    public function isRevoked(): bool
    {
        // `lte(now())`, not strictly past (SHOULD #3, wizard packet 1
        // review): a revocation dated exactly now has happened, and
        // `isPast()`'s strict `<` would leave it one tick away from counting.
        return $this->revokedAt !== null && ! $this->revokedAt->isFuture();
    }
}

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
        // Owner of its prefix, or a read-only companion of the owner
        // (`PrefixRole`). Last and defaulted, so every existing positional
        // caller keeps meaning what it meant: an owner.
        public PrefixRole $prefixRole = PrefixRole::Owner,
        // The product a consumer is bound to; null for every other role.
        public ?string $tokenProduct = null,
    ) {}

    /**
     * A read-only companion of the prefix's owner: it reads what the owner
     * reads and never writes — the prefix guards refuse it as a writer.
     */
    public function isPrefixReader(): bool
    {
        return $this->prefixRole === PrefixRole::Reader;
    }

    /**
     * Whether it may write under its prefix. Asked instead of "is it a
     * reader", so a role added later is refused until somebody says otherwise.
     */
    public function ownsPrefix(): bool
    {
        return $this->prefixRole === PrefixRole::Owner;
    }

    public function isRevoked(): bool
    {
        // Any revokedAt counts — the same single definition as the Eloquent
        // model, prefixIsLive() and the prefix partial index (PR #98 security
        // review).
        return $this->revokedAt !== null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * A family application calling ventPay for one tenant.
 */
final readonly class ServiceIdentity
{
    /**
     * @param  list<string>  $scopes  the granted set — already narrowed to what the client holds
     */
    public function __construct(
        public string $clientId,
        public string $tenantId,
        public array $scopes = [],
        // The client's world (ADR 0004 §7): a test client never reaches live rows.
        public bool $livemode = false,
        // The one product whose tokens it may use (`PrefixRole::Consumer`);
        // null: not bound to one.
        public ?string $tokenProduct = null,
    ) {}

    /**
     * Exact match only. A prefix is not a scope: "reporting" must not open
     * "reporting.read", and "reporting.read" must not open anything below it.
     */
    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}

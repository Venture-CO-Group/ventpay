<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * A member of the operator organization as ventSSO reports it. Nothing is
 * stored here: the list is read from ventSSO each time.
 */
final readonly class OrganizationMember
{
    public function __construct(
        public string $userId,
        public ?string $name,
        public ?string $email,
        /** owner | admin | member */
        public string $role,
        /** active | suspended | invited */
        public string $status,
    ) {}

    /** Owners are people's: ventSSO refuses every service write on them. */
    public function isOwner(): bool
    {
        return $this->role === 'owner';
    }
}

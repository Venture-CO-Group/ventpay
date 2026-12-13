<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/** An invitation ventSSO issued — never the link (a credential the invitee gets by e-mail), only its mask. */
final readonly class MemberInvitation
{
    public function __construct(
        public string $id,
        public string $role,
        public string $status,
        public ?string $emailMasked,
        public ?string $expiresAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use DateTimeInterface;

/** One line of the read-only member list. The ventSSO subject stays out of it. */
final readonly class MemberView
{
    /**
     * @param  list<string>  $roles  the last platform-level roles seen
     */
    public function __construct(
        public ?string $name,
        public ?string $email,
        public array $roles,
        public ?DateTimeInterface $lastSeenAt,
    ) {}
}

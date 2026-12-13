<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * What every membership write carries besides its subject: who asked, why, and
 * the key that makes a retry a replay.
 *
 * `actorSubject` is the ventSSO subject of the signed-in administrator. ventSSO
 * wants it as `on_behalf_of` — the user id, an integer — so that its audit names
 * the person behind the key's call. A subject that is not one (a development
 * identity) cannot be sent, and the write does not go out without it.
 */
final readonly class MemberChange
{
    public function __construct(
        public string $actorSubject,
        public MemberReason $reason,
        public ?string $idempotencyKey = null,
    ) {}

    /** The ventSSO user id as an integer, or null when the subject is not one. */
    public function onBehalfOf(): ?int
    {
        return preg_match('/^[1-9][0-9]{0,17}$/', $this->actorSubject) === 1 ? (int) $this->actorSubject : null;
    }
}

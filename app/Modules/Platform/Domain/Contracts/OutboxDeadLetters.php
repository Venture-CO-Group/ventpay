<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * The outbox events the relay gave up on (HUMAN-QUEUE #94 c): what they are,
 * and the way back. Inside the bound tenant and world.
 *
 * A dead-lettered event is unfinished business — a ledger entry not booked,
 * a webhook not sent — and an operator is told about each one by e-mail
 * (`OperatorAlert::OUTBOX_DEAD_LETTER`). Replaying it returns it to the relay
 * with its attempts reset; it is then delivered once, in recorded order, like
 * any other event. Nothing is rewritten: the payload stays what it was.
 */
interface OutboxDeadLetters
{
    /**
     * Oldest first.
     *
     * @return list<array{id: string, name: string, attempts: int, last_error_type: string|null, dead_lettered_at: string}>
     */
    public function list(int $limit = 100): array;

    /** False when `$eventId` is not a dead letter here. */
    public function replay(string $eventId): bool;
}

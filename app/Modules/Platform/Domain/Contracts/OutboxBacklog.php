<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * What the outbox still holds undelivered (HUMAN-QUEUE #70).
 *
 * A listener that depends on an EARLIER event having been handled asks here.
 * The relay delivers in recorded order but steps past a failure, so a credit
 * note can reach the ledger while the finalisation it corrects is still
 * retrying — or dead-lettered — and be booked against a receivable that is
 * not there.
 */
interface OutboxBacklog
{
    /**
     * Whether an event of this name, whose payload carries this value under
     * this key, is recorded and not yet delivered — pending, retrying or
     * dead-lettered — in the bound tenant.
     */
    public function holds(string $eventName, string $payloadKey, string $value): bool;
}

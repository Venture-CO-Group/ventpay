<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain;

use RuntimeException;

/**
 * An event that corrects something the ledger has not booked yet
 * (HUMAN-QUEUE #70, owner decision of 2026-09-28).
 *
 * Thrown so the relay retries it: a credit note booked before its
 * finalisation puts a negative receivable and negative output VAT on the
 * books, and if the finalisation is dead-lettered they stay there. Retried
 * behind it, the correction either follows the finalisation in or reaches
 * the dead letter beside it — visible, in both cases.
 */
final class AwaitingEarlierEvent extends RuntimeException
{
    public static function for(string $event, string $earlier, string $documentId): self
    {
        return new self("{$event} for billing document {$documentId} waits for its {$earlier}, which is not booked yet.");
    }
}

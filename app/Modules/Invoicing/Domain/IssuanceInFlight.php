<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use RuntimeException;

/**
 * Somebody else is asking the provider for this document right now.
 *
 * Not an error about the document, and deliberately not a silent return: from
 * the queue's side a silent return is indistinguishable from success, so the
 * work would be marked done while nobody is doing it. Raised, it becomes an
 * ordinary retry — by which time the other attempt has either finished (and
 * the document is issued, so the next call returns it) or died (and its lease
 * has expired, so the next call takes over).
 */
final class IssuanceInFlight extends RuntimeException
{
    public static function forDocument(string $fiscalDocumentId): self
    {
        return new self(
            "Fiscal document {$fiscalDocumentId} is already being issued by another attempt; "
            .'this one stands down and the queue will come back.'
        );
    }
}

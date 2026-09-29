<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Ramsey\Uuid\Uuid;

/**
 * The `billing_document.finalized` event's id (HUMAN-QUEUE #70).
 *
 * DETERMINISTIC, like `VoidEvent`'s, and for the same reason: a journal entry
 * does not name its document, so the id is the only way the ledger can find
 * the entry a finalisation booked. Two things need that:
 *
 * - a correction (credit note, void, write-off, VAT reversal) must not be
 *   booked before it — asked of the ledger's OWN journal, not of the outbox,
 *   whose "published" mark is set when a relay claims an event, before any
 *   listener has run;
 * - the correction converts at the quotation that entry USED, not at a date
 *   re-looked-up later, which can find a newer quote for the same day.
 *
 * A document is finalised once (only from `draft`), so one id per document.
 */
final class FinalizedEvent
{
    public const NAME = 'billing_document.finalized';

    /** Fixed forever: changing it would orphan every correction's lookup. */
    private const NAMESPACE = '0193f1c2-6a1e-7b4d-9c3a-5e2f8d7b1a05';

    public static function idFor(string $documentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, self::NAME.':'.$documentId)->toString();
    }
}

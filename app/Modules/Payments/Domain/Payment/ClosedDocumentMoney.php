<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use Ramsey\Uuid\Uuid;

/**
 * Money that settled on a document that owes nothing any more — voided, or
 * credited in full (HUMAN-QUEUE #85, owner decision 2026-10-15) — booked as
 * owed back: `payment.received_on_closed_document`, 1100 D / 2400 K.
 *
 * Its id is deterministic for the reason `FeeEvent` gives: the settlement path
 * tolerates running again, the document stays closed, and `recordOnce()`'s key
 * guards only while the outbox row is kept (30 days). A notification replayed
 * after that would otherwise be booked a second time; with the same id, the
 * ledger's `source_event_id` check recognises it.
 */
final class ClosedDocumentMoney
{
    public const EVENT = 'payment.received_on_closed_document';

    /** A fixed namespace: changing it re-books everything once more. */
    private const NAMESPACE = 'b3f8b1a4-5e1c-4c7e-9a52-2f0d8e6c7a85';

    public static function idFor(string $tenantId, string $paymentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, $tenantId.':'.$paymentId)->toString();
    }
}

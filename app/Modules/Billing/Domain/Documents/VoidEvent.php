<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use Ramsey\Uuid\Uuid;

/**
 * The `billing_document.voided` event — its id and its payload, in ONE place.
 *
 * Two callers build it: `void()` when a document is voided, and
 * `ventpay:ledger-backfill-voids` for documents voided before the ledger had
 * a mapping for it. If they built it separately they could disagree, and the
 * disagreement that matters is the id.
 *
 * A DETERMINISTIC ID. The ledger posts idempotently on `(tenant, source event
 * id)`, and a journal entry does not name the document it came from — so the
 * id is the only thing that can keep a backfill from reversing a void the
 * relay has already reversed. A document is voided at most once (only from
 * `open`, and `void` is terminal), so one id per document is exactly right.
 * The relay's original, random ids could not serve: delivered outbox rows are
 * pruned, and the backfill would have nothing to look them up by.
 */
final class VoidEvent
{
    public const NAME = 'billing_document.voided';

    /** Fixed forever: changing it would let a backfill book every void twice. */
    private const NAMESPACE = '0193f1c2-6a1e-7b4d-9c3a-5e2f8d7b1a04';

    public static function idFor(string $documentId): string
    {
        return Uuid::uuid5(self::NAMESPACE, self::NAME.':'.$documentId)->toString();
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(DocumentRef $document, string $reason, string $occurredAt): array
    {
        return [
            'billing_document_id' => $document->id,
            'subscription_id' => $document->subscriptionId,
            'reason' => $reason,
            // PUBLISHED as the document's total — the /v1 webhook contract,
            // unchanged. The ledger does not read it for a void.
            'total_minor' => $document->total->amountMinor,
            'currency' => $document->total->currency->code,
            // What the ledger reverses: only what is still standing. A credit
            // note has already taken its own share back through its own entry.
            // Internal — not in `published_fields`, so no webhook carries them.
            'outstanding_minor' => $document->outstanding()->amountMinor,
            'outstanding_tax_minor' => $document->outstandingTax()->amountMinor,
            'occurred_at' => $occurredAt,
        ];
    }
}

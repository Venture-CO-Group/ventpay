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
    public static function payload(DocumentRef $document, string $reason): array
    {
        if ($document->finalizedAt === null) {
            // Only an open document can be voided, and an open document was
            // finalized. A void without that moment has no rate to reverse at.
            throw new \InvalidArgumentException("Billing document {$document->id} was never finalized.");
        }

        $payload = [
            'billing_document_id' => $document->id,
            'source' => $document->source->value,
            'subscription_id' => $document->subscriptionId,
            'reason' => $reason,
            // PUBLISHED as the document's total — the /v1 webhook contract,
            // unchanged. The ledger does not read it for a void.
            'total_minor' => $document->total->amountMinor,
            'currency' => $document->total->currency->code,
            // What the ledger reverses: only what is still standing — a credit
            // note has already taken its own share back through its own entry.
            //
            // `ledger_`-prefixed and on `PublishedPayload`'s blocklist. The
            // first version said "not in published_fields, so no webhook
            // carries them" — but the published payload is a DENY-list, and
            // they went out on /v1.
            'ledger_outstanding_minor' => $document->outstanding()->amountMinor,
            'ledger_outstanding_tax_minor' => $document->outstandingTax()->amountMinor,
            // The quotation to CONVERT at: the finalisation's, not the void's.
            // The period is the void's day; the forint figures must be the
            // ones that were booked, or the book-currency column keeps a
            // residue after a supply that never happened — the review measured
            // 1200 = −1270, 4100 = +1000, 2100 = +270 on a 127 EUR document
            // when the rate moved from 400 to 410. `LedgerPoster::reverse()`
            // carries the original rate for the same reason.
            'ledger_fx_as_of' => $document->finalizedAt->toIso8601String(),
        ];

        if ($document->sellsTokens()) {
            // Booked by `token_package.voided`, against the liability; the
            // ledger steps aside for this one (M6.4b).
            $payload['ledger_scope'] = TokenPackageEvents::LEDGER_SCOPE;
        }

        return $payload;
    }
}

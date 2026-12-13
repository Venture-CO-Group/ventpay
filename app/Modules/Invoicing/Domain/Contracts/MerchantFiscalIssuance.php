<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

/**
 * A merchant's fiscal documents, issued in the merchant's name from the
 * merchant's own invoicer account (ADR 0012 8., Connect V7b).
 *
 * ventPay asks, records what came back and records the asking either way: it
 * never generates a serial number and never calls the tax authority (6th
 * prohibition). The payment is never held up by the invoice — the two
 * lifecycles are separate; a document that cannot be issued is a `failed` row
 * with a code the merchant can act on, and an event.
 *
 * Idempotent by the thing the document answers (the payment, the refund):
 * asking twice returns the same row and calls nobody.
 */
interface MerchantFiscalIssuance
{
    /**
     * Opens what a succeeded payment calls for: an advance invoice for a
     * deposit, a final invoice for a balance that has an advance, one invoice
     * otherwise.
     *
     * @return string|null the document's id; null when the payment is not one a document follows
     */
    public function openForPayment(string $merchantPaymentId): ?string;

    /**
     * Opens the storno (full refund) or correction (partial) a refund calls
     * for, on the document its payment was invoiced by.
     *
     * @return string|null null when there is nothing to correct (no document, or it never issued)
     */
    public function openForRefund(string $merchantRefundId): ?string;

    /**
     * One attempt, if the document is due: provider outcomes are recorded, never thrown.
     */
    public function issue(string $documentId): void;

    /**
     * What a sweep should hand to the queue: pending documents whose time has
     * come, and issued ones whose PDF is not archived yet.
     *
     * @return list<string>
     */
    public function due(): array;

    /**
     * Puts failed / abandoned documents of the merchant (and guest) whose code
     * the fix clears back in the queue.
     *
     * @param  list<string>  $errorCodes
     * @return list<string> the ids put back
     */
    public function requeue(string $merchantId, array $errorCodes, ?string $customerId = null): array;

    /**
     * A person established what the system could not, or fixed what it cannot:
     * the document goes back in the queue. The attempt counter is NOT reset —
     * how often the provider was asked is a fact about the document.
     */
    public function reopen(string $documentId, string $reason, string $operator): void;
}

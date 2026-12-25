<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\MerchantFiscal\FinalInvoiceRefused;
use DateTimeInterface;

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
     * otherwise — and for a balance of a booking a final invoice already
     * settled (`settles_deposit`), the correction that increases that final
     * invoice (v1.38.1, HUMAN-QUEUE #155 (6)).
     *
     * @return string|null the document's id; null when the payment is not one a document follows
     */
    public function openForPayment(string $merchantPaymentId): ?string;

    /**
     * The final invoice "after the appointment" (v1.35.0, HUMAN-QUEUE #152 (a)):
     * a booking paid only as a deposit, whose remainder ventPay never charges.
     * It deducts the deposit's advance invoice and states the deposit as the
     * full price; it names the deposit's payment and follows no payment of its
     * own. Opened pending — the issuing is the same as every other document's.
     *
     * @param  string|null  $serviceDate  Y-m-d, the day of the service; null is the merchant's today
     * @return string the document's id
     *
     * @throws FinalInvoiceRefused
     */
    public function openFinalAfterAppointment(string $depositPaymentId, ?string $serviceDate): string;

    /**
     * The reconciliation sweep (v1.35.0): payments whose money arrived within
     * [$since, $before) and that have no document — their event was lost — are
     * given the one they call for, through `openForPayment()` (idempotent: the
     * payment's primary document is unique). Bounded: at most `$limit`
     * documents and the configured number of payments read per call; the
     * returned cursor is where the next call goes on (null: the window was
     * read to its end — the next call starts over). A payment whose opening
     * throws is logged and audited by id and exception class and skipped:
     * one poisoned payment does not stall the rest.
     *
     * @return array{opened: list<string>, failed: list<string>, scanned: int, next_cursor: string|null, capped: bool}
     */
    public function reconcileMissing(DateTimeInterface $since, DateTimeInterface $before, int $limit, ?string $cursor = null): array;

    /**
     * Opens the storno (full refund) or correction (partial) a refund calls
     * for, on the document its payment was invoiced by — or, for the deposit a
     * final invoice settled and for a balance added to it, on that final
     * invoice (v1.38.1): full → storno, partial → correction, never a storno
     * once it has been corrected.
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

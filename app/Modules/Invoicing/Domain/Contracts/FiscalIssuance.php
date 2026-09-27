<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

/**
 * Obtaining a fiscal document for a billing document (specifikáció 13.2).
 *
 * One method, and it is deliberately not called "issue": ventPay does not issue
 * anything. It asks a provider to, records what came back, and records the
 * asking either way.
 *
 * Idempotent by the document rather than by the caller. Whether this is the
 * first attempt, a retry after an outage, or a duplicate job is not the
 * caller's problem to track — asking twice for a document that already exists
 * returns the same row and calls nobody.
 */
interface FiscalIssuance
{
    /**
     * @return string the fiscal document's id, whatever state it ended in
     */
    public function issueFor(string $billingDocumentId): string;

    /**
     * Keeps the buyer — name, address, tax number — the customer's invoices
     * were made out to, before the customer is forgotten (M6.6a). A later
     * correction of those invoices is built from it; the live record is gone
     * by then. Idempotent: the first snapshot stands.
     */
    public function retainBuyer(string $customerId): void;

    /**
     * A fiscal correction for one credit note (specifikáció 13.3).
     *
     * Keyed on the CREDIT NOTE, not the billing document: a document can be
     * credited more than once, and each credit note is its own real, numbered,
     * tax-reported document. Asking twice for the same one returns the same
     * row and calls nobody, exactly as issuing does.
     *
     * @return string the fiscal document's id, whatever state it ended in
     */
    public function correctFor(string $creditId): string;

    /**
     * Put a `failed` or `abandoned` fiscal document back in the queue's reach.
     *
     * THE WAY OUT, and it did not exist. Two paths close a document without
     * one: a provider's refusal, and a storno whose outcome could not be
     * established — and the second says in its own message that it is waiting
     * for a person. It was waiting with nothing to wait for: `perform()`
     * returns early on every non-pending state, and no command in this system
     * moved one back. What the second reviewer named is what
     * `ventpay:reverse-vat` says about tax steps generally — a step only a
     * `psql` history knows about is the same defect as an automatic one
     * nobody decided.
     *
     * Not a retry, and the difference matters: a person has established
     * something the system could not, and the reason records what. The
     * attempt counter is NOT reset — how many times the provider was asked is
     * a fact about the document, and a reopening does not unmake it.
     */
    public function reopen(string $fiscalDocumentId, string $reason, string $operator): void;
}

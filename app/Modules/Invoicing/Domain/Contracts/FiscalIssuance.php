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
}

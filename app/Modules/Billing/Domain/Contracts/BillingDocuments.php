<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Documents\DocumentRef;

/**
 * What can be done to a billing document once it exists.
 *
 * Deliberately small. A document is written by the run and then only ever
 * moves through its states — there is no "edit". Specifikáció 10.2 makes that
 * a rule about money: a finalised document is corrected by a credit note, not
 * by changing what it said.
 */
interface BillingDocuments
{
    public function find(string $documentId): DocumentRef;

    /**
     * draft → open. Freezes the amounts and, from M3, the tax.
     */
    public function finalize(string $documentId): DocumentRef;

    /**
     * open → paid, once the money has actually arrived.
     *
     * Here rather than in Payments, even though Payments is what knows the
     * money arrived: the document is Billing's row, and a module that reaches
     * into another's table is a boundary crossing no import check would catch.
     * Payments asks; Billing decides whether the document is in a state that
     * can be paid at all.
     */
    public function markPaid(string $documentId, string $paymentReference): DocumentRef;

    /**
     * Voids a finalised document, leaving its lines exactly as they were.
     *
     * Asks the ledger for a reversing entry through the outbox rather than
     * calling it: the ledger is append-only, and a void that half-succeeded
     * would be a document nobody can explain.
     */
    public function void(string $documentId, string $reason): DocumentRef;

    /**
     * Give up on collecting it (specifikáció 15.2).
     *
     * Not the same as voiding: a voided document was never owed, and an
     * uncollectible one was owed and will not be paid. The supply happened,
     * the invoice was real, and the loss is a loss rather than a reduction of
     * revenue — which is exactly what the ledger mapping does with it.
     *
     * Idempotent: a document already written off comes back unchanged rather
     * than raising, because the run that writes it off can be repeated.
     */
    public function writeOff(string $documentId, string $reason): DocumentRef;
}

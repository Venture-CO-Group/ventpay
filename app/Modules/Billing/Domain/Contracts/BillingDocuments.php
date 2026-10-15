<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Documents\CreditNoteRef;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;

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
     * Gives up a token package's DRAFT — a sale that never became a document
     * (M6.4b): parked for a tax review past its day of supply, or ordered and
     * not wanted. Draft to void, with nothing to reverse: nothing was booked,
     * issued or charged. Idempotent; refused for anything but a token draft.
     */
    public function abandonDraft(string $documentId, string $reason): DocumentRef;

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
     *
     * What is given up on is what is still OUTSTANDING — the total less
     * whatever credit notes have already taken off it. A document credited in
     * full has nothing left to give up on, and writing off its original gross
     * would book a loss for money that was formally handed back.
     */
    public function writeOff(string $documentId, string $reason): DocumentRef;

    /**
     * Issue a credit note against a finalised document (specifikáció 10.2).
     *
     * The correction this interface's own comment promises, and until now the
     * one billing document event with no producer: revenue went into the
     * ledger and never came out (HUMAN-QUEUE #55).
     *
     * The amount is GROSS, because that is what a person deciding to give
     * money back decides. Its tax content is apportioned from the document's
     * own frozen figures — never recomputed from a rate, which would be the
     * eleventh prohibition and would also be wrong: a rate that has changed
     * since must not reach back into a document already issued.
     *
     * Partial credits are the normal case, and several may follow one another.
     * Each apportions the REMAINING tax across what it takes and what it
     * leaves, so the parts add up to the original exactly however the document
     * is cut up.
     *
     * IDEMPOTENT ON THE KEY, because the third prohibition says so and because
     * a credit note is exactly the kind of thing a double-submitted form
     * issues twice. Two credit notes for the same amount are two credit notes
     * only when the caller says so with two different keys; the same key
     * returns the document unchanged and emits nothing.
     *
     * Only an OPEN or PAID document can be credited. A draft has claimed
     * nothing yet, a voided one has already been reversed in full, and an
     * uncollectible one has been written off at its full gross — crediting
     * that would take the same receivable out twice and, together with the VAT
     * reversal, reduce the same output tax twice.
     *
     * @param  Money  $amount  gross, in the document's currency, positive, and
     *                         no more than what is left uncredited
     */
    public function credit(string $documentId, Money $amount, string $reason, string $idempotencyKey): DocumentRef;

    /**
     * A credit note on a PAID token package sale, for its unspent net
     * (M6.4b PR 6). The caller has taken the unspent tokens out of the
     * wallet; `$net` is exactly what they were worth. The tax credited is the
     * standing tax in the share `$net` is of the standing net, with one
     * rounding, and the gross is the two together. Books against the
     * liability through `token_package.credited`, not against revenue.
     */
    public function creditTokenSale(string $documentId, Money $net, string $reason, string $idempotencyKey): CreditNoteRef;

    /**
     * Reverse the output tax on a written-off receivable (HUMAN-QUEUE #1/b).
     *
     * Separate from `writeOff` because Áfa tv. 77. § (7) makes reducing output
     * tax conditional — on the receivable being uncollectible in the law's
     * sense, on the customer having been notified, on documentary proof — and
     * none of those is established by a dunning run. Owner decision of
     * 2026-09-19: the write-off books the gross as a loss, and this is the
     * separate, human step that takes the tax back out of it.
     *
     * Refuses a second time rather than passing quietly. `writeOff` is called
     * by a repeatable scheduled pass and so returns unchanged when it has
     * already happened; this is called by a person, and a second attempt means
     * somebody believed it had not been done. Reducing the same output tax
     * twice is a tax shortfall.
     *
     * Reverses the OUTSTANDING tax: whatever a credit note has already taken
     * back has already reduced the output tax through its own entry, and
     * reversing the document's original figure would reduce it twice over.
     *
     * @param  string  $operator  who decided, in their own words. The audit
     *                            actor on a console run is the system, so
     *                            without this the trail says why the output
     *                            tax fell and not who decided it should.
     */
    public function reverseVat(string $documentId, string $reason, string $operator): DocumentRef;

    /**
     * Money that arrived on a written-off claim (HUMAN-QUEUE #91, owner
     * decision 2026-10-15): recorded on the document under its lock and
     * booked as other income, the VAT restored where it was reversed, the
     * rest owed back. Once per payment, durably; a no-op on a document that
     * is not written off.
     */
    public function recordRecovery(string $documentId, string $paymentId, Money $arrived, ?Carbon $settledAt): void;

    /** Whether this payment's money was booked as a recovery (#91). */
    public function wasRecovery(string $paymentId): bool;

    /**
     * One credit note, by its id.
     *
     * Here because Invoicing needs it: a fiscal correction corrects a credit
     * note, and reading `billing_document_credits` from another module is the
     * tenth prohibition — the crossing no import check can see, because a raw
     * table name has no namespace.
     */
    public function creditNote(string $creditId): CreditNoteRef;

    /**
     * Written off, and still holding VAT nobody has reversed.
     *
     * The other half of the owner's decision of 2026-09-20 (HUMAN-QUEUE #1):
     * a write-off books the NET as a loss and leaves the VAT portion of the
     * claim standing until somebody establishes that Áfa tv. 77. § (7)
     * applies. That is the right treatment — a claim whose tax we have not
     * recovered is still a claim — and it has one consequence nobody had a
     * way to see.
     *
     * The receivable now carries VAT on documents already given up on. There
     * is no aging report in this system, the reconciliation looks at the bank
     * account rather than the claim, and `ventpay:reverse-vat` takes a
     * document id — so the reversal waited on somebody REMEMBERING. What is
     * not listed is not done.
     *
     * @return list<DocumentRef> oldest first, because the oldest is the one
     *                           whose window is closing
     */
    public function awaitingVatReversal(): array;
}

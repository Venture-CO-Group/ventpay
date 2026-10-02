<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Documents\OpenDocumentWindow;
use Illuminate\Support\Carbon;

/**
 * The documents the billing cycle moves along (HUMAN-QUEUE #73, 2/2).
 *
 * The run raises drafts; nothing used to move them further. These are the
 * questions the cycle asks of Billing's own tables, kept here so the cycle
 * itself reads no table.
 */
interface BillingCycleDocuments
{
    /**
     * Drafts the run parked for a tax review, oldest first.
     *
     * @return list<string>
     */
    public function awaitingTaxReview(): array;

    /**
     * Asks the Tax module again about one parked draft, and when it can now
     * decide, writes the tax into the draft IN PLACE — header, lines and the
     * determination — rather than raising a new document: the period was
     * settled when the draft was raised.
     *
     * @return bool whether the tax is now decided
     */
    public function reassessTax(string $documentId): bool;

    /**
     * Run-raised drafts whose tax is decided, oldest first.
     *
     * @return list<string>
     */
    public function readyToFinalize(): array;

    /**
     * Run-raised documents still open that were finalised at or after
     * `$since` AND whose period ended at or after it — a CANDIDATE set, not
     * the final answer (HUMAN-QUEUE #95 b; PR #101 review, BLOCKING B1): the
     * actual, per-document decision — whether each one is still inside ITS
     * OWN first-charge window, stop history included — is the caller's, with
     * both clocks `OpenDocumentWindow` carries.
     *
     * @return list<OpenDocumentWindow>
     */
    public function openFinalizedSince(Carbon $since): array;

    /**
     * Run-raised documents still open that were finalised, or whose period
     * ended, BEFORE `$before` — another CANDIDATE set, the complement of
     * `openFinalizedSince()` for the SAME `$before`: together the two cover
     * every open, run-raised document exactly once, whatever `$before` is.
     *
     * @return list<OpenDocumentWindow>
     */
    public function openFinalizedBefore(Carbon $before): array;

    /**
     * Token package drafts whose tax is decided and whose day of supply has
     * not passed — ready to be finalised and charged (M6.4b).
     *
     * @return list<string>
     */
    public function tokenDraftsReady(Carbon $at): array;

    /**
     * Token package drafts whose day of supply has passed: finalised now, the
     * invoice would state a supply day the ledger does not book on, so they
     * are given up and the customer orders again.
     *
     * @return list<string>
     */
    public function tokenDraftsExpired(Carbon $at): array;

    /**
     * Finalised token package documents still open with no payment at all —
     * a charge that never started (no mandated card by then, or a refusal
     * before the payment was recorded). Nothing else collects them: dunning
     * starts on a failed payment, and the first charge is subscriptions'.
     *
     * Only those finalised since `$since` — the first-charge window: an order
     * issued while payments were off, or before the customer had a card, is
     * not charged by surprise months later. The older ones are for
     * `tokenDocumentsOpenBefore()` to count.
     *
     * @return list<string>
     */
    public function tokenDocumentsUncharged(Carbon $since): array;

    /**
     * Open token package documents finalised before `$since`.
     *
     * @return list<string>
     */
    public function tokenDocumentsOpenBefore(Carbon $since): array;

    /**
     * Token package documents paid since `$since` — for the cycle to check
     * each was credited to its wallet. The credit runs on the payment event;
     * one that dead-lettered would otherwise leave money in and no tokens out,
     * with nobody told.
     *
     * @return list<string>
     */
    public function tokenDocumentsPaidSince(Carbon $since): array;
}

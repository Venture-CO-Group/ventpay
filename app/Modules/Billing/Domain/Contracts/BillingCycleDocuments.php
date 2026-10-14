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
     * EVERY run-raised document still open — no cutoff (HUMAN-QUEUE #95 b;
     * PR #101 review, round 2 NIT): whether one is still inside ITS OWN
     * first-charge window, stop history included, is a PER-DOCUMENT
     * decision the caller makes with both clocks `OpenDocumentWindow`
     * carries — a `$since` parameter here would only ever be an SQL
     * prefilter, and a prefilter whose caller already has to ask the same
     * question about every row it returns, with a value wide enough to
     * never actually exclude one, filters nothing. Said once, honestly,
     * rather than carrying a parameter that looks like it narrows the set
     * and does not.
     *
     * @return list<OpenDocumentWindow>
     */
    public function openSubscriptionDocuments(): array;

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

    /**
     * Token package documents paid in `[$from, $until)` (#88): the band just
     * past the self-healing look-back, where an order paid and never credited
     * stops being retried — the cycle raises it instead of letting it drop.
     *
     * @return list<string>
     */
    public function tokenDocumentsPaidBetween(Carbon $from, Carbon $until): array;

    /**
     * When the document was paid (#88); for a row paid before the moment was
     * kept, when it last changed — the reading the cycle had before.
     */
    public function paidAt(string $documentId): ?Carbon;
}

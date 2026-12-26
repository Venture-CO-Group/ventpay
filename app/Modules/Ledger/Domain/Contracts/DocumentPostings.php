<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

use App\Modules\Ledger\Domain\Query\AccountMovement;
use App\Modules\Ledger\Domain\Query\DocumentPosting;
use Illuminate\Support\Carbon;

/**
 * The ledger's output VAT and revenue, grouped by the billing document an
 * entry moves (M7.10, specifikáció 11, 14).
 *
 * A Query for reporting: it reads the journal's own lines — the forint column
 * fixed at posting — so the VAT analytics are a breakdown OF the ledger and
 * can never disagree with it. Same horizon rule as `Journal`: only settled
 * entries, window `[from, to)`.
 */
interface DocumentPostings
{
    /** The marker in `vatBaseUndeterminable()` for VAT movements that name no billing document. */
    public const NO_DOCUMENT = '-';

    /**
     * Credits less debits on the output VAT account, per document.
     *
     * @return list<DocumentPosting> ordered by document id, the entries without a document last
     */
    public function outputVat(Carbon $from, Carbon $to, ?int $settledBelow = null): array;

    /**
     * The VAT BASE per billing document: the net of the entries whose booking
     * rule moves the output VAT account — credits less debits on the rule's net
     * line, ENTRY BY ENTRY, from the source event, never by account.
     *
     * So the base is the subscription revenue of `billing_document.finalized`
     * and `.credited`/`.voided`, the voucher liability (2300) of
     * `token_package.purchased`/`.credited`/`.voided`, and the net a recovery
     * brings back together with the VAT it restores. A VAT reversal on a
     * written-off receivable takes the written-off net out of the base, as the
     * recovery later puts it back: over write-off and recovery, one base and one VAT. What a rule that does not
     * move the VAT account books (token consumption 2300 → 4200, exchange gain,
     * a recovery that restores no VAT) is not a base: see `otherRevenue()`.
     * Derived from the posting rules in the configuration, not listed here.
     *
     * @return list<DocumentPosting>
     */
    public function vatBase(Carbon $from, Carbon $to, ?int $settledBelow = null): array;

    /**
     * Credits less debits on the output VAT account over the whole window —
     * the ledger's own VAT total the per-document breakdown is checked against.
     */
    public function outputVatTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int;

    /**
     * Debits less credits on the provider fee account.
     */
    public function providerFees(Carbon $from, Carbon $to, ?int $settledBelow = null): int;

    /**
     * Debits less credits on the chargeback fee account.
     */
    public function chargebackFees(Carbon $from, Carbon $to, ?int $settledBelow = null): int;

    /**
     * Documents whose VAT base CANNOT be determined for the window: the VAT was
     * reversed, but the written-off net cannot be tied to that reversal exactly
     * (a partial or repeated reversal, or no write-off entry on the document) —
     * and documents carrying a 2100 movement that no known VAT rule booked (a
     * manual posting, a reversal, a description that matches nothing); a movement
     * with no document at all is marked `NO_DOCUMENT`.
     * Their VAT stays in the figures and their base is left as booked — flagged,
     * never invented.
     *
     * @return list<string> billing document ids
     */
    public function vatBaseUndeterminable(Carbon $from, Carbon $to, ?int $settledBelow = null): array;

    /**
     * The same base as one number over the whole window, by a SEPARATE query:
     * the ledger total the per-document breakdown is checked against.
     */
    public function vatBaseTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int;

    /**
     * The revenue-type accounts' movement that is NOT a VAT base (4800 exchange
     * gain, 4200 consumed tokens, 4900 other income …), one line per account
     * with a remainder, ordered by code. A line says WHY it is outside:
     * `advance_taxed` for revenue booked out of a voucher whose VAT was paid at
     * the sale, `other` otherwise.
     *
     * @return list<AccountMovement>
     */
    public function otherRevenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array;
}

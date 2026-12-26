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
    /**
     * Credits less debits on the output VAT account, per document.
     *
     * @return list<DocumentPosting> ordered by document id, the entries without a document last
     */
    public function outputVat(Carbon $from, Carbon $to, ?int $settledBelow = null): array;

    /**
     * Credits less debits on the SALES revenue accounts, per document: the
     * accounts `billing_document.finalized` and `.credited` post the net to —
     * the base the output VAT is charged on. Derived from the posting rules
     * and the chart, not listed here. Other revenue (realised exchange gain,
     * recovered write-offs …) is not a VAT base: see `otherRevenue()`.
     *
     * @return list<DocumentPosting>
     */
    public function revenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array;

    /**
     * Credits less debits on the output VAT account over the whole window —
     * the ledger's own total the per-document breakdown is checked against.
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
     * Credits less debits on all the sales revenue accounts together over the
     * whole window — the ledger's own total of the VAT base.
     */
    public function salesRevenueTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int;

    /**
     * The revenue-type accounts that are NOT a VAT base (4800 exchange gain,
     * 4900 other income …), one line per account that moved, ordered by code.
     *
     * @return list<AccountMovement>
     */
    public function otherRevenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array;
}

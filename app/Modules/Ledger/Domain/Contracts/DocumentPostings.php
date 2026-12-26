<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Contracts;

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
     * Credits less debits on the accounts of type revenue, per document.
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
}

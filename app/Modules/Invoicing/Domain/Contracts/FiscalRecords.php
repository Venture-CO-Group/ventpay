<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Invoicing\FiscalRecord;

/**
 * The fiscal documents behind one billing document — its invoice, and any
 * storno or correction that followed — for the admin screen.
 */
interface FiscalRecords
{
    /**
     * Oldest first: the invoice, then what corrected it.
     *
     * @return list<FiscalRecord>
     */
    public function forBillingDocument(string $billingDocumentId): array;

    /**
     * How many fiscal documents of these billing documents are not finished —
     * pending or failed, a supply with no invoice issued yet (M6.6a: such a
     * customer cannot be forgotten until the invoice exists).
     *
     * @param  list<string>  $billingDocumentIds
     */
    public function unfinishedAmong(array $billingDocumentIds): int;
}

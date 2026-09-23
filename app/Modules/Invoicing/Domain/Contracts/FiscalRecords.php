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
}

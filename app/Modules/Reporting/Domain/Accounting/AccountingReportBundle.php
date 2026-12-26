<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\Accounting;

/**
 * Everything one accounting report contains, read at one moment from one
 * world: the thing the three writers render.
 */
final readonly class AccountingReportBundle
{
    /**
     * @param  list<FiscalDocumentRow>  $fiscalDocuments
     */
    public function __construct(
        public ReportMeta $meta,
        public TrialBalance $trialBalance,
        public VatAnalytics $vat,
        public array $fiscalDocuments,
        public PspReconciliationReport $psp,
    ) {}
}

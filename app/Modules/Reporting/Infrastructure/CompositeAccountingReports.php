<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Invoicing\Domain\Contracts\FiscalDocumentRegister;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRegisterRow;
use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\Query\AccountMovement;
use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\FiscalDocumentRow;
use App\Modules\Reporting\Domain\Accounting\NonVatRevenueLine;
use App\Modules\Reporting\Domain\Accounting\PspReconciliationReport;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Accounting\TrialBalance;
use App\Modules\Reporting\Domain\Accounting\TrialBalanceRow;
use App\Modules\Reporting\Domain\Accounting\VatAnalytics;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use Illuminate\Support\Carbon;

/**
 * The accounting report, composed from the modules that own the facts —
 * read-only, as every report here: the ledger says what was booked, Tax what
 * each document's VAT was decided as, Invoicing which serial numbers the
 * invoicer issued, Billing what the documents add up to. No other module's
 * table is read.
 *
 * ONE HORIZON for every ledger read, taken once: the trial balance, the VAT
 * postings and the withheld flag then describe the same set of entries, which
 * is what lets the VAT breakdown be checked against the ledger's total.
 */
final readonly class CompositeAccountingReports implements AccountingReports
{
    public function __construct(
        private Journal $journal,
        private DocumentPostings $postings,
        private LedgerBrowse $chart,
        private Ledger $ledger,
        private ReconciliationReadout $reconciliation,
        private FiscalDocumentRegister $register,
        private BillingDocumentBrowse $documents,
        private TaxDeterminations $determinations,
        private Currencies $currencies,
        private TenantContext $tenants,
    ) {}

    public function bundle(ReportPeriod $period): AccountingReportBundle
    {
        $huf = $this->currencies->get('HUF');
        $horizon = $this->journal->settledBelow();
        $month = $this->reconciliation->forMonth($period->year, $period->month);

        $meta = new ReportMeta(
            period: $period,
            livemode: $this->tenants->mode() === Mode::Live,
            provisional: ! $this->ledger->isAuthoritative(),
            periodClosed: $month->closed,
            generatedAt: Carbon::now(),
        );

        $movement = $this->journal->trialBalance($period->from, $period->to, $horizon);
        $trial = $this->trialBalance($movement, $period, $huf, $horizon);

        $vatPostings = $this->postings->outputVat($period->from, $period->to, $horizon);
        $revenuePostings = $this->postings->vatBase($period->from, $period->to, $horizon);

        $documentIds = array_values(array_unique(array_filter(
            array_map(fn (DocumentPosting $p): ?string => $p->documentId, [...$vatPostings, ...$revenuePostings]),
        )));

        $vat = VatAnalytics::build(
            $vatPostings,
            $revenuePostings,
            $this->determinations->forDocuments($documentIds),
            ledgerVat: Money::of($this->postings->outputVatTotal($period->from, $period->to, $horizon), $huf),
            ledgerNet: Money::of($this->postings->vatBaseTotal($period->from, $period->to, $horizon), $huf),
            book: $huf,
            undeterminable: $this->postings->vatBaseUndeterminable($period->from, $period->to, $horizon),
        );

        $psp = new PspReconciliationReport(
            pspFees: Money::of($this->postings->providerFees($period->from, $period->to, $horizon), $huf),
            chargebackFees: Money::of($this->postings->chargebackFees($period->from, $period->to, $horizon), $huf),
            reconciliation: $month,
        );

        $other = array_map(
            fn (AccountMovement $line): NonVatRevenueLine => new NonVatRevenueLine($line->account, $line->name, Money::of($line->hufMinor, $huf), $line->kind),
            $this->postings->otherRevenue($period->from, $period->to, $horizon),
        );

        return new AccountingReportBundle($meta, $trial, $vat, $this->fiscalDocuments($period), $psp, $other);
    }

    /**
     * @param  array<string, array{debit: int, credit: int}>  $movement
     */
    private function trialBalance(array $movement, ReportPeriod $period, Currency $huf, int $horizon): TrialBalance
    {
        $chart = [];

        foreach ($this->chart->accounts() as $account) {
            $chart[$account->code] = $account;
        }

        $rows = [];
        $debit = 0;
        $credit = 0;

        foreach ($movement as $code => $totals) {
            $account = $chart[$code] ?? null;

            $rows[] = new TrialBalanceRow(
                account: (string) $code,
                name: $account->name ?? '',
                type: $account === null ? '' : $account->type->value,
                debit: Money::of($totals['debit'], $huf),
                credit: Money::of($totals['credit'], $huf),
            );

            $debit += $totals['debit'];
            $credit += $totals['credit'];
        }

        usort($rows, fn (TrialBalanceRow $a, TrialBalanceRow $b): int => strcmp($a->account, $b->account));

        return new TrialBalance(
            $rows,
            Money::of($debit, $huf),
            Money::of($credit, $huf),
            $this->journal->withheld($period->from, $period->to, $horizon),
        );
    }

    /**
     * @return list<FiscalDocumentRow>
     */
    private function fiscalDocuments(ReportPeriod $period): array
    {
        $rows = $this->register->issuedBetween($period->from, $period->to);

        // Totals only for an invoice, and only one query for all of them. A
        // storno or a correction has a sign and a partial amount that the
        // billing document's total does not state, and guessing it here would
        // be arithmetic standing in for the invoicer's document.
        $invoiceDocuments = $this->documents->byIds(array_values(array_unique(array_map(
            fn (FiscalRegisterRow $r): string => $r->billingDocumentId,
            array_filter($rows, fn (FiscalRegisterRow $r): bool => $r->kind === FiscalDocumentKind::Invoice),
        ))));

        return array_map(function (FiscalRegisterRow $row) use ($invoiceDocuments): FiscalDocumentRow {
            $document = $row->kind === FiscalDocumentKind::Invoice ? ($invoiceDocuments[$row->billingDocumentId] ?? null) : null;

            return new FiscalDocumentRow(
                number: $row->number,
                kind: $row->kind->value,
                issuedAt: $row->issuedAt,
                billingDocumentId: $row->billingDocumentId,
                isFiscal: $row->isFiscal,
                total: $document?->total,
                tax: $document?->tax,
            );
        }, $rows);
    }
}

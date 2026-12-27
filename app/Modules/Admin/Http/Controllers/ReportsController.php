<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationRunRow;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\Export\ReportFormat;
use App\Modules\Reporting\Domain\Accounting\FiscalDocumentRow;
use App\Modules\Reporting\Domain\Accounting\NonVatRevenueLine;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Accounting\TrialBalanceRow;
use App\Modules\Reporting\Domain\Accounting\VatBucket;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatementExports;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use App\Modules\Reporting\Domain\Contracts\ReportExports;
use App\Modules\Reporting\Domain\Statement\CurrencyStatement;
use App\Modules\Reporting\Domain\Statement\StatementLine;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Riportok" (M7.10): the accounting report of one month on screen — trial
 * balance, VAT analytics, fiscal documents, provider fees and reconciliation —
 * plus the close and the file exports. `finance` and above.
 *
 * THE PAGE ADDS NOTHING UP. Every amount arrives formatted for the request's
 * locale; the integers behind them stay on the server. While the ledger is
 * not authoritative the page says so (the same words the files carry).
 */
final class ReportsController
{
    private const MONTHS_LISTED = 12;

    public function __invoke(
        Request $request,
        AdminScope $scope,
        AccountingReports $reports,
        ReconciliationReadout $reconciliation,
        ReportExports $exports,
        Tenants $tenants,
        Currencies $currencies,
        CurrencyStatements $currencyStatements,
        CurrencyStatementExports $statementExports,
    ): Response {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Reports', ['tenant' => null]);
        }

        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);
        $subject = $identity instanceof SsoIdentity ? $identity->subject : '';
        $locale = MoneyDisplay::requestLocale();

        return $scope->forTenant($tenantId, function () use ($request, $reports, $reconciliation, $exports, $tenants, $currencies, $currencyStatements, $statementExports, $tenantId, $subject, $locale): Response {
            $zone = $tenants->timezone();
            $months = $this->months($zone);
            $labels = array_map(fn (ReportPeriod $p): string => $p->label(), $months);

            // A month label that is not one of the listed ones — or not a
            // label at all — is the newest ended month, never an error page.
            $asked = $request->query('period');
            $period = is_string($asked) ? ReportPeriod::parse($asked, $zone) : null;
            $period = $period !== null && in_array($period->label(), $labels, true) ? $period : $this->latestEnded($months);

            $bundle = $reports->bundle($period);
            $statementBundle = $currencyStatements->forPeriod($period);
            // The selected month's readout is read once and reused; the other
            // eleven months need only whether they are closed: one query.
            $status = $reconciliation->forMonth($period->year, $period->month);
            $closed = array_flip($reconciliation->closedMonths());

            return Inertia::render('Reports', [
                'tenant' => $tenantId,
                'period' => $period->label(),
                'periods' => array_map(
                    fn (ReportPeriod $p): array => ['label' => $p->label(), 'closed' => isset($closed[$p->label()]), 'ended' => $p->hasEnded()],
                    $months,
                ),
                'provisional' => $bundle->meta->provisional,
                'watermark' => $bundle->meta->watermark(),
                'livemode' => $bundle->meta->livemode,
                'periodStatus' => [
                    'closed' => $status->closed,
                    'ended' => $period->hasEnded(),
                    'covered' => $status->covered,
                    'coveredUntil' => $status->coveredUntil?->toIso8601String(),
                    'openItems' => $status->openItems,
                    'closable' => $period->hasEnded() && $status->closable(),
                ],
                'trialBalance' => $this->trial($bundle, $locale),
                'vat' => $this->vat($bundle, $locale),
                // Its own card on the page: never summed into the VAT base.
                'nonBase' => array_map(fn (NonVatRevenueLine $line): array => [
                    'account' => $line->account,
                    'name' => $line->name,
                    'amount' => $line->amount->displayIn($locale),
                    'kind' => $line->kind,
                ], $bundle->otherRevenue),
                'fiscal' => array_map(fn (FiscalDocumentRow $row): array => [
                    'number' => $row->number,
                    'kind' => $row->kind,
                    'issuedAt' => $row->issuedAt->toIso8601String(),
                    'document' => $row->billingDocumentId,
                    'total' => $row->total?->displayIn($locale),
                    'tax' => $row->tax?->displayIn($locale),
                    'fiscal' => $row->isFiscal,
                ], $bundle->fiscalDocuments),
                'psp' => [
                    'fees' => $bundle->psp->pspFees->displayIn($locale),
                    'chargebacks' => $bundle->psp->chargebackFees->displayIn($locale),
                    'runs' => array_map(fn (ReconciliationRunRow $run): array => [
                        'provider' => $run->provider,
                        'from' => $run->periodStart->toIso8601String(),
                        'until' => $run->periodEnd->toIso8601String(),
                        'currency' => $run->currency,
                        'state' => $run->state,
                        // The provider's, our recorded and the ledger's figure are
                        // in the run's own currency: shown as the server formats them.
                        'provider_total' => $this->minor($currencies, $run->providerTotalMinor, $run->currency, $locale),
                        'recorded_total' => $this->minor($currencies, $run->recordedTotalMinor, $run->currency, $locale),
                        'ledger_total' => $run->ledgerTotalMinor === null ? null : $this->minor($currencies, $run->ledgerTotalMinor, $run->currency, $locale),
                        'openItems' => $run->openItems,
                    ], $bundle->psp->reconciliation->runs),
                ],
                // Not a zero: nothing records a payout (HUMAN-QUEUE).
                'payout' => ['status' => $bundle->psp->payoutStatus],
                'exports' => array_map(fn ($export): array => [
                    'id' => $export->id,
                    'period' => $export->periodLabel(),
                    'format' => $export->format->value,
                    'status' => $export->status,
                    'createdAt' => $export->createdAt->toIso8601String(),
                ], $exports->recent($subject, 8)),
                'formats' => array_map(fn (ReportFormat $f): string => $f->value, ReportFormat::cases()),
                // M7.11: one statement per currency, formatted here; the page adds nothing up.
                'statements' => array_map(fn (CurrencyStatement $s): array => $this->statement($s, $locale), $statementBundle->statements),
                'statementWithheld' => $statementBundle->withheld,
                'statementExports' => array_map(fn ($export): array => [
                    'id' => $export->id,
                    'period' => $export->periodLabel(),
                    'currency' => $export->currency,
                    'format' => $export->format->value,
                    'status' => $export->status,
                    'createdAt' => $export->createdAt->toIso8601String(),
                ], $statementExports->recent($subject, 8)),
                'statementFormats' => ['csv', 'pdf'],
            ]);
        });
    }

    /**
     * The newest first: the month under way and the eleven before it.
     *
     * @return list<ReportPeriod>
     */
    private function months(string $zone): array
    {
        $now = now()->setTimezone($zone);
        $months = [];

        for ($i = 0; $i < self::MONTHS_LISTED; $i++) {
            $at = $now->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $months[] = new ReportPeriod($at->year, $at->month, $zone);
        }

        return $months;
    }

    /** @param list<ReportPeriod> $months */
    private function latestEnded(array $months): ReportPeriod
    {
        foreach ($months as $month) {
            if ($month->hasEnded()) {
                return $month;
            }
        }

        return $months[0];
    }

    /** @return array<string, mixed> */
    private function statement(CurrencyStatement $statement, string $locale): array
    {
        return [
            'currency' => $statement->currency->code,
            'lines' => array_map(fn (StatementLine $line): array => [
                'account' => $line->account,
                'name' => $line->name,
                'opening' => $line->opening->displayIn($locale),
                'debits' => $line->debits->displayIn($locale),
                'credits' => $line->credits->displayIn($locale),
                'closing' => $line->closing()->displayIn($locale),
            ], $statement->lines),
            'opening' => $statement->opening()->displayIn($locale),
            'debits' => $statement->debits()->displayIn($locale),
            'credits' => $statement->credits()->displayIn($locale),
            'closing' => $statement->closing()->displayIn($locale),
            'balances' => $statement->balances(),
        ];
    }

    /** @return array<string, mixed> */
    private function trial(AccountingReportBundle $bundle, string $locale): array
    {
        $trial = $bundle->trialBalance;

        return [
            'rows' => array_map(fn (TrialBalanceRow $row): array => [
                'account' => $row->account,
                'name' => $row->name,
                'type' => $row->type,
                'debit' => $row->debit->displayIn($locale),
                'credit' => $row->credit->displayIn($locale),
            ], $trial->rows),
            'totalDebit' => $trial->totalDebit->displayIn($locale),
            'totalCredit' => $trial->totalCredit->displayIn($locale),
            'balances' => $trial->balances(),
            'withheld' => $trial->withheld,
        ];
    }

    /** @return array<string, mixed> */
    private function vat(AccountingReportBundle $bundle, string $locale): array
    {
        $vat = $bundle->vat;
        $huf = $vat->ledgerVat->currency;

        return [
            'buckets' => array_map(fn (VatBucket $bucket): array => [
                'treatment' => $bucket->treatment,
                'country' => $bucket->country,
                'rate' => $bucket->rateBps === null ? null : $this->rate($bucket->rateBps),
                'net' => $bucket->net->displayIn($locale),
                'vat' => $bucket->vat->displayIn($locale),
                'documents' => $bucket->documents,
            ], $vat->buckets),
            'totalNet' => Money::of($vat->totalNet(), $huf)->displayIn($locale),
            'totalVat' => Money::of($vat->totalVat(), $huf)->displayIn($locale),
            'ledgerNet' => $vat->ledgerNet->displayIn($locale),
            'ledgerVat' => $vat->ledgerVat->displayIn($locale),
            // The breakdown against the ledger's own total, bit for bit.
            'agrees' => $vat->agreesWithLedger(),
            // Documents whose base cannot be determined: the screen says so, loudly.
            'undeterminable' => $vat->undeterminable,
        ];
    }

    private function minor(Currencies $currencies, int $amount, string $currency, string $locale): string
    {
        return Money::of($amount, $currencies->get($currency))->displayIn($locale);
    }

    /** Basis points as a percentage, by integers. */
    private function rate(int $bps): string
    {
        $fraction = rtrim(str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT), '0');

        return intdiv($bps, 100).($fraction === '' ? '' : '.'.$fraction).'%';
    }
}

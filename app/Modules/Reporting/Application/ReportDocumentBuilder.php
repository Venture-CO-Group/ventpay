<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationRunRow;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportSection;
use App\Modules\Reporting\Domain\Accounting\FiscalDocumentRow;
use App\Modules\Reporting\Domain\Accounting\NonVatRevenueLine;
use App\Modules\Reporting\Domain\Accounting\TrialBalanceRow;
use App\Modules\Reporting\Domain\Accounting\VatBucket;

/**
 * Turns a report bundle into the one document the three writers print.
 *
 * Nothing is computed here but labels and layout: every amount is the
 * bundle's, printed as stored. A forint amount is an integer cell; any other
 * currency prints as a decimal string built from its minor units with integer
 * arithmetic (`Money::formatted`), so no float exists anywhere on the path.
 */
final class ReportDocumentBuilder
{
    public function __construct(private readonly Currencies $currencies) {}

    public function build(AccountingReportBundle $bundle, string $locale): ReportDocument
    {
        $meta = $bundle->meta;
        $t = fn (string $key, array $replace = []): string => (string) trans('accounting.'.$key, $replace, $locale);

        $header = [];

        if ($meta->watermark() !== null) {
            $header[] = $meta->watermark();
        }

        $header[] = $t($meta->livemode ? 'world.live' : 'world.test');
        $header[] = $t($meta->periodClosed ? 'period.closed' : 'period.open', ['period' => $meta->period->label()]);
        $header[] = $t('generated', ['at' => $meta->generatedAt->copy()->utc()->format('Y-m-d H:i').' UTC']);

        return new ReportDocument(
            title: $t('title', ['period' => $meta->period->label()]),
            headerLines: $header,
            sections: array_values(array_filter([
                $this->trialBalance($bundle, $t),
                $this->vat($bundle, $t),
                // Its own table: nobody sums these into the base above.
                $this->nonBase($bundle, $t),
                $this->fiscal($bundle, $t),
                $this->psp($bundle, $t),
            ])),
            watermark: $meta->watermark(),
        );
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function trialBalance(AccountingReportBundle $bundle, callable $t): ReportSection
    {
        $trial = $bundle->trialBalance;

        $rows = array_map(fn (TrialBalanceRow $row): array => [
            new ReportCell($row->account),
            new ReportCell($row->name),
            new ReportCell($row->type === '' ? '' : $t('type.'.$row->type)),
            $this->huf($row->debit),
            $this->huf($row->credit),
        ], $trial->rows);

        $rows[] = [new ReportCell(''), new ReportCell($t('trial.total')), new ReportCell(''), $this->huf($trial->totalDebit), $this->huf($trial->totalCredit)];
        $rows[] = [new ReportCell(''), new ReportCell($t($trial->balances() ? 'trial.balances' : 'trial.unbalanced')), new ReportCell(''), new ReportCell(''), new ReportCell('')];

        if ($trial->withheld) {
            $rows[] = [new ReportCell(''), new ReportCell($t('trial.withheld')), new ReportCell(''), new ReportCell(''), new ReportCell('')];
        }

        return new ReportSection($t('trial.title'), [$t('trial.account'), $t('trial.name'), $t('trial.type'), $t('trial.debit'), $t('trial.credit')], $rows);
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function vat(AccountingReportBundle $bundle, callable $t): ReportSection
    {
        $vat = $bundle->vat;

        $rows = array_map(fn (VatBucket $bucket): array => [
            new ReportCell($t('vat.treatments.'.$bucket->treatment)),
            new ReportCell($bucket->country ?? '-'),
            new ReportCell($bucket->rateBps === null ? '-' : $this->rate($bucket->rateBps)),
            $this->huf($bucket->net),
            $this->huf($bucket->vat),
            new ReportCell((string) $bucket->documents, $bucket->documents),
        ], $vat->buckets);

        $blank = new ReportCell('');
        $rows[] = [new ReportCell($t('vat.total')), $blank, $blank, new ReportCell((string) $vat->totalNet(), $vat->totalNet()), new ReportCell((string) $vat->totalVat(), $vat->totalVat()), $blank];
        $rows[] = [new ReportCell($t('vat.ledger')), $blank, $blank, $this->huf($vat->ledgerNet), $this->huf($vat->ledgerVat), $blank];
        // Loud: a document whose VAT was reversed but whose base cannot be tied to it.
        foreach ($vat->undeterminable as $documentId) {
            $rows[] = [new ReportCell($t('vat.undeterminable', ['document' => $documentId === DocumentPostings::NO_DOCUMENT ? $t('vat.no_document') : $documentId])), $blank, $blank, $blank, $blank, $blank];
        }

        $rows[] = [new ReportCell($t('vat.difference')), $blank, $blank, new ReportCell((string) $vat->netDifference(), $vat->netDifference()), new ReportCell((string) $vat->vatDifference(), $vat->vatDifference()), $blank];

        return new ReportSection($t('vat.title'), [$t('vat.treatment'), $t('vat.country'), $t('vat.rate'), $t('vat.net'), $t('vat.vat'), $t('vat.documents')], $rows);
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function nonBase(AccountingReportBundle $bundle, callable $t): ?ReportSection
    {
        if ($bundle->otherRevenue === []) {
            return null;
        }

        $rows = array_map(fn (NonVatRevenueLine $line): array => [
            new ReportCell($line->account),
            new ReportCell($line->name),
            $this->huf($line->amount),
            new ReportCell($t('nonbase.kinds.'.$line->kind)),
        ], $bundle->otherRevenue);

        $rows[] = [new ReportCell(''), new ReportCell($t('nonbase.note')), new ReportCell(''), new ReportCell('')];

        return new ReportSection($t('nonbase.title'), [$t('nonbase.account'), $t('nonbase.name'), $t('nonbase.amount'), $t('nonbase.why')], $rows);
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function fiscal(AccountingReportBundle $bundle, callable $t): ReportSection
    {
        $rows = array_map(fn (FiscalDocumentRow $row): array => [
            new ReportCell($row->number),
            new ReportCell($t('fiscal.kinds.'.$row->kind)),
            new ReportCell($row->issuedAt->copy()->utc()->format('Y-m-d H:i')),
            new ReportCell($row->billingDocumentId),
            // The billing document's total, for an invoice only, as text: a
            // foreign amount is never a float cell.
            new ReportCell($row->total === null ? '' : $this->plain($row->total)),
            new ReportCell($row->tax === null ? '' : $this->plain($row->tax)),
            new ReportCell($row->total === null ? '' : $row->total->currency->code),
            new ReportCell($t($row->isFiscal ? 'fiscal.yes' : 'fiscal.no')),
        ], $bundle->fiscalDocuments);

        return new ReportSection(
            $t('fiscal.title'),
            [$t('fiscal.number'), $t('fiscal.kind'), $t('fiscal.issued'), $t('fiscal.document'), $t('fiscal.total'), $t('fiscal.tax'), 'ISO', $t('fiscal.fiscal')],
            $rows,
        );
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function psp(AccountingReportBundle $bundle, callable $t): ReportSection
    {
        $psp = $bundle->psp;
        $month = $psp->reconciliation;
        $blank = new ReportCell('');

        $coverage = match (true) {
            $month->covered => $t('psp.covered'),
            $month->coveredUntil === null => $t('psp.none'),
            default => $t('psp.partial', ['until' => $month->coveredUntil->copy()->utc()->format('Y-m-d H:i').' UTC']),
        };

        $rows = [
            [new ReportCell($t('psp.fees')), $this->huf($psp->pspFees), $blank, $blank, $blank, $blank, $blank, $blank],
            [new ReportCell($t('psp.chargebacks')), $this->huf($psp->chargebackFees), $blank, $blank, $blank, $blank, $blank, $blank],
            // NOT a zero: ventPay records no payout, so there is no figure to show.
            [new ReportCell($t('psp.payouts')), new ReportCell($t('psp.payouts_unavailable')), $blank, $blank, $blank, $blank, $blank, $blank],
            [new ReportCell($t('psp.coverage')), new ReportCell($coverage), $blank, $blank, $blank, $blank, $blank, $blank],
            [new ReportCell($t('psp.open_items')), new ReportCell((string) $month->openItems, $month->openItems), $blank, $blank, $blank, $blank, $blank, $blank],
        ];

        foreach ($month->runs as $run) {
            $rows[] = $this->run($run, $t);
        }

        return new ReportSection(
            $t('psp.title'),
            [$t('psp.item'), $t('psp.amount'), $t('psp.window'), $t('psp.currency'), $t('psp.state'), $t('psp.provider_total'), $t('psp.recorded_total'), $t('psp.ledger_total')],
            $rows,
        );
    }

    /**
     * @param  callable(string, array<string, string>=): string  $t
     * @return list<ReportCell>
     */
    private function run(ReconciliationRunRow $run, callable $t): array
    {
        // The run's own currency, as decimal text from integer arithmetic: 12.50 EUR
        // is twelve-fifty as decimal text, never the raw minor unit.
        $currency = $this->currencies->get($run->currency);
        $minor = fn (int $amount): ReportCell => new ReportCell($this->plain(Money::of($amount, $currency)));

        return [
            new ReportCell($run->provider),
            new ReportCell(''),
            new ReportCell($run->periodStart->format('Y-m-d').' – '.$run->periodEnd->format('Y-m-d')),
            new ReportCell($run->currency),
            new ReportCell($run->state),
            $minor($run->providerTotalMinor),
            $minor($run->recordedTotalMinor),
            $run->ledgerTotalMinor === null ? new ReportCell($t('psp.na')) : $minor($run->ledgerTotalMinor),
        ];
    }

    private function huf(Money $money): ReportCell
    {
        return new ReportCell((string) $money->amountMinor, $money->amountMinor);
    }

    /** `12.50` — the amount without its currency code, from integer arithmetic. */
    private function plain(Money $money): string
    {
        return explode(' ', $money->formatted())[0];
    }

    /** Basis points as a percentage, by integers: 2700 → 27%, 550 → 5.5%. */
    private function rate(int $bps): string
    {
        $whole = intdiv($bps, 100);
        $fraction = rtrim(str_pad((string) ($bps % 100), 2, '0', STR_PAD_LEFT), '0');

        return $whole.($fraction === '' ? '' : '.'.$fraction).'%';
    }
}

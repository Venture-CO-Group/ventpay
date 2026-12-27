<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Accounting\Export\ReportCell;
use App\Modules\Reporting\Domain\Accounting\Export\ReportDocument;
use App\Modules\Reporting\Domain\Accounting\Export\ReportSection;
use App\Modules\Reporting\Domain\Statement\CurrencyStatement;
use App\Modules\Reporting\Domain\Statement\StatementBundle;
use App\Modules\Reporting\Domain\Statement\StatementLine;

/**
 * Turns one currency's statement into the document the writers print (M7.11).
 *
 * Nothing is computed here but labels and layout: every amount is the
 * statement's own, printed as stored. A whole-unit currency (forint) is an
 * integer cell; any other prints as a decimal string built from its minor
 * units with integer arithmetic (`Money::formatted`) — no float exists on the
 * path, and the amount is never converted: it is in the currency it was booked in.
 */
final class CurrencyStatementDocumentBuilder
{
    public function build(StatementBundle $bundle, CurrencyStatement $statement, string $locale): ReportDocument
    {
        $meta = $bundle->meta;
        $t = fn (string $key, array $replace = []): string => (string) trans('statement.'.$key, $replace, $locale);
        $code = $statement->currency->code;

        $header = [];

        if ($meta->watermark() !== null) {
            $header[] = $meta->watermark();
        }

        $header[] = $t($meta->livemode ? 'world.live' : 'world.test');
        $header[] = $t($meta->periodClosed ? 'period.closed' : 'period.open', ['period' => $meta->period->label()]);
        $header[] = $t('sign', ['currency' => $code]);
        $header[] = $t('generated', ['at' => $meta->generatedAt->copy()->utc()->format('Y-m-d H:i').' UTC']);

        return new ReportDocument(
            title: $t('title', ['currency' => $code, 'period' => $meta->period->label()]),
            headerLines: $header,
            sections: [$this->section($bundle, $statement, $t, $code)],
            watermark: $meta->watermark(),
        );
    }

    /** @param callable(string, array<string, string>=): string $t */
    private function section(StatementBundle $bundle, CurrencyStatement $statement, callable $t, string $code): ReportSection
    {
        $blank = new ReportCell('');

        $rows = array_map(fn (StatementLine $line): array => [
            new ReportCell($line->account),
            new ReportCell($line->name),
            $this->amount($line->opening),
            $this->amount($line->debits),
            $this->amount($line->credits),
            $this->amount($line->closing()),
        ], $statement->lines);

        if ($rows === []) {
            $rows[] = [$blank, new ReportCell($t('none')), $blank, $blank, $blank, $blank];
        }

        $rows[] = [$blank, new ReportCell($t('total')), $this->amount($statement->opening()), $this->amount($statement->debits()), $this->amount($statement->credits()), $this->amount($statement->closing())];
        $rows[] = [$blank, new ReportCell($t($statement->balances() ? 'balances' : 'unbalanced')), $blank, $blank, $blank, $blank];

        if ($bundle->withheld) {
            $rows[] = [$blank, new ReportCell($t('withheld')), $blank, $blank, $blank, $blank];
        }

        return new ReportSection(
            $t('section', ['currency' => $code]),
            [$t('account'), $t('name'), $t('opening'), $t('debits'), $t('credits'), $t('closing')],
            $rows,
        );
    }

    private function amount(Money $money): ReportCell
    {
        // Whole units only for a zero-exponent currency; anything else is text, never a float cell.
        if ($money->currency->exponent === 0) {
            return new ReportCell((string) $money->amountMinor, $money->amountMinor);
        }

        return new ReportCell(explode(' ', $money->formatted())[0]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\CurrencyPositions;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBrowse;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\LedgerAccount;
use App\Modules\Ledger\Domain\Query\CurrencyAccountPosition;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use App\Modules\Reporting\Domain\Statement\CurrencyStatement;
use App\Modules\Reporting\Domain\Statement\StatementBundle;
use App\Modules\Reporting\Domain\Statement\StatementLine;
use Illuminate\Support\Carbon;

/**
 * The statements, composed from what the Ledger's Domain says: one horizon read
 * once, the positions of every currency and account, the chart for the names.
 * No table of another module is touched and nothing is converted — each line is
 * in the currency it was booked in, so there is no second rounding anywhere.
 */
final readonly class CompositeCurrencyStatements implements CurrencyStatements
{
    public function __construct(
        private Journal $journal,
        private CurrencyPositions $positions,
        private LedgerBrowse $chart,
        private Ledger $ledger,
        private ReconciliationReadout $reconciliation,
        private Currencies $currencies,
        private TenantContext $tenants,
    ) {}

    public function forPeriod(ReportPeriod $period): StatementBundle
    {
        $horizon = $this->journal->settledBelow();

        $meta = new ReportMeta(
            period: $period,
            livemode: $this->tenants->mode() === Mode::Live,
            provisional: ! $this->ledger->isAuthoritative(),
            periodClosed: $this->reconciliation->forMonth($period->year, $period->month)->closed,
            generatedAt: Carbon::now(),
        );

        $names = [];

        foreach ($this->chart->accounts() as $account) {
            $names[$account->code] = $account;
        }

        /** @var array<string, list<StatementLine>> $byCurrency */
        $byCurrency = [];

        foreach ($this->positions->positions($period->from, $period->to, $horizon) as $position) {
            $byCurrency[$position->currency][] = $this->line($position, $names);
        }

        ksort($byCurrency);

        $statements = [];

        foreach ($byCurrency as $code => $lines) {
            $statements[] = new CurrencyStatement($this->currencies->get((string) $code), $lines);
        }

        // From the beginning of time, not the period's start: an unsettled entry BEFORE the
        // period moves the opening balance just as one inside it moves the movement.
        return new StatementBundle($meta, $statements, $this->journal->withheld(null, $period->to, $horizon));
    }

    /**
     * @param  array<string, LedgerAccount>  $names
     */
    private function line(CurrencyAccountPosition $position, array $names): StatementLine
    {
        $currency = $this->currencies->get($position->currency);
        $account = $names[$position->account] ?? null;

        return new StatementLine(
            account: $position->account,
            name: $account->name ?? '',
            type: $account === null ? '' : $account->type->value,
            opening: Money::of($position->openingMinor, $currency),
            debits: Money::of($position->debitMinor, $currency),
            credits: Money::of($position->creditMinor, $currency),
        );
    }
}

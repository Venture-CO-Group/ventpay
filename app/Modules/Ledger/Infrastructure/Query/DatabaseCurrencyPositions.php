<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure\Query;

use App\Modules\Ledger\Domain\Contracts\CurrencyPositions;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\CurrencyAccountPosition;
use App\Modules\Platform\Domain\Money\Rounding;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * Per currency and account: the balance before the window and the window's own
 * debits and credits, from the journal lines in ONE query. Tenant and world are
 * the row level policies' (as for every other read of the journal); the sums are
 * numeric in the database and range-checked on the way out, so nothing wraps.
 */
final readonly class DatabaseCurrencyPositions implements CurrencyPositions
{
    public function __construct(
        private DatabaseManager $database,
        private Journal $journal,
    ) {}

    public function positions(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        $settledBelow ??= $this->journal->settledBelow();

        $rows = $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.occurred_at', '<', $to)
            ->where(fn (Builder $q) => DatabaseJournal::settled($q, $settledBelow, 'journal_entries'))
            ->selectRaw(
                'journal_lines.currency as currency, journal_lines.account_code as account,
                 sum(case when journal_entries.occurred_at < ? then journal_lines.debit_minor - journal_lines.credit_minor else 0 end) as opening,
                 sum(case when journal_entries.occurred_at >= ? then journal_lines.debit_minor else 0 end) as debit,
                 sum(case when journal_entries.occurred_at >= ? then journal_lines.credit_minor else 0 end) as credit',
                [$from, $from, $from],
            )
            ->groupBy('journal_lines.currency', 'journal_lines.account_code')
            ->havingRaw('sum(case when journal_entries.occurred_at < ? then journal_lines.debit_minor - journal_lines.credit_minor else 0 end) <> 0
                or sum(case when journal_entries.occurred_at >= ? then journal_lines.debit_minor + journal_lines.credit_minor else 0 end) <> 0', [$from, $from])
            ->orderBy('currency')
            ->orderBy('account')
            ->get();

        $positions = [];

        foreach ($rows as $row) {
            $positions[] = new CurrencyAccountPosition(
                currency: trim((string) $row->currency),
                account: trim((string) $row->account),
                openingMinor: Rounding::toIntExact((string) $row->opening),
                debitMinor: Rounding::toIntExact((string) $row->debit),
                creditMinor: Rounding::toIntExact((string) $row->credit),
            );
        }

        return $positions;
    }
}

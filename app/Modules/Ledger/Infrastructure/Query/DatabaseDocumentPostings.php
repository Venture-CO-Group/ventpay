<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure\Query;

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Money\Rounding;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

final readonly class DatabaseDocumentPostings implements DocumentPostings
{
    /** The chart's output VAT account (`Fizetendő ÁFA`). */
    private const OUTPUT_VAT = '2100';

    /** The chart's provider fee and chargeback fee accounts. */
    private const PSP_FEE = '5100';

    private const CHARGEBACK_FEE = '5200';

    public function __construct(
        private DatabaseManager $database,
        private Journal $journal,
    ) {}

    public function outputVat(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        return $this->grouped($from, $to, $settledBelow, fn (Builder $q) => $q->where('journal_lines.account_code', self::OUTPUT_VAT));
    }

    public function revenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        return $this->grouped($from, $to, $settledBelow, fn (Builder $q) => $q
            ->join('ledger_accounts', 'ledger_accounts.code', '=', 'journal_lines.account_code')
            ->where('ledger_accounts.type', 'revenue'));
    }

    public function outputVatTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        return -$this->debitBalance(self::OUTPUT_VAT, $from, $to, $settledBelow);
    }

    public function providerFees(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        return $this->debitBalance(self::PSP_FEE, $from, $to, $settledBelow);
    }

    public function chargebackFees(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        return $this->debitBalance(self::CHARGEBACK_FEE, $from, $to, $settledBelow);
    }

    private function debitBalance(string $account, Carbon $from, Carbon $to, ?int $settledBelow): int
    {
        $movement = $this->journal->trialBalance($from, $to, $settledBelow);
        $row = $movement[$account] ?? null;

        return $row === null ? 0 : $row['debit'] - $row['credit'];
    }

    /**
     * @param  callable(Builder): mixed  $accounts
     * @return list<DocumentPosting>
     */
    private function grouped(Carbon $from, Carbon $to, ?int $settledBelow, callable $accounts): array
    {
        $settledBelow ??= $this->journal->settledBelow();

        $query = $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.occurred_at', '>=', $from)
            ->where('journal_entries.occurred_at', '<', $to)
            ->where(fn (Builder $q) => DatabaseJournal::settled($q, $settledBelow, 'journal_entries'));

        $accounts($query);

        $rows = $query
            ->selectRaw('journal_entries.billing_document_id as document,
                sum(case when journal_lines.credit_minor > 0 then journal_lines.huf_amount_minor
                         else -journal_lines.huf_amount_minor end) as net')
            ->groupBy('journal_entries.billing_document_id')
            // NULLS LAST: the entries that name no document close the list.
            ->orderByRaw('journal_entries.billing_document_id asc nulls last')
            ->get();

        $postings = [];

        foreach ($rows as $row) {
            $postings[] = new DocumentPosting(
                $row->document === null ? null : (string) $row->document,
                Rounding::toIntExact((string) $row->net),
            );
        }

        return $postings;
    }
}

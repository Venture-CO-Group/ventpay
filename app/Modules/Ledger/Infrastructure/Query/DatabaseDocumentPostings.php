<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure\Query;

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\AccountMovement;
use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Platform\Domain\Money\Rounding;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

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
            ->whereIn('journal_lines.account_code', $this->salesRevenueAccounts()));
    }

    public function salesRevenueTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        $movement = $this->journal->trialBalance($from, $to, $settledBelow);
        $total = 0;

        foreach ($this->salesRevenueAccounts() as $account) {
            $row = $movement[$account] ?? null;
            $total += $row === null ? 0 : $row['credit'] - $row['debit'];
        }

        return $total;
    }

    public function otherRevenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        $movement = $this->journal->trialBalance($from, $to, $settledBelow);
        $sales = $this->salesRevenueAccounts();
        $lines = [];

        $accounts = $this->database->connection()->table('ledger_accounts')
            ->where('type', 'revenue')->orderBy('code')->get(['code', 'name']);

        foreach ($accounts as $account) {
            $code = (string) $account->code;
            $row = $movement[$code] ?? null;

            if (in_array($code, $sales, true) || $row === null) {
                continue;
            }

            $lines[] = new AccountMovement($code, (string) $account->name, $row['credit'] - $row['debit']);
        }

        return $lines;
    }

    /**
     * The revenue accounts the document postings credit the NET to: the lines
     * of the `finalized` and `credited` mappings that name the `net` amount, on
     * an account the chart types as revenue. Read from the rules, so a new
     * sales account added there is a VAT base without a change here — and an
     * account only a recovery or an exchange difference posts to is not.
     *
     * @return list<string>
     */
    private function salesRevenueAccounts(): array
    {
        $codes = [];

        foreach (['finalized', 'credited'] as $event) {
            /** @var list<array{account?: string, amount?: string}> $lines */
            $lines = Config::get("ventpay.ledger.mappings.billing_document.{$event}.lines", []);

            foreach ($lines as $line) {
                if (($line['amount'] ?? null) === 'net' && isset($line['account'])) {
                    $codes[$line['account']] = true;
                }
            }
        }

        $revenue = $this->database->connection()->table('ledger_accounts')
            ->where('type', 'revenue')->whereIn('code', array_map('strval', array_keys($codes)))
            ->orderBy('code')->pluck('code')->map(fn (mixed $c): string => (string) $c)->all();

        return array_values($revenue);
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

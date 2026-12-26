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

    /** A net line's role names: `net`, `outstanding_net`, `recovered_net`. */
    private const NET_ROLE = '/(^|_)net$/';

    /** The roles of the supply itself; any other net role counts only beside a VAT line. */
    private const SUPPLY_ROLES = ['net', 'outstanding_net'];

    public function __construct(
        private DatabaseManager $database,
        private Journal $journal,
    ) {}

    public function outputVat(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        return $this->grouped($from, $to, $settledBelow, fn (Builder $q) => $q->where('journal_lines.account_code', self::OUTPUT_VAT));
    }

    public function vatBase(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        return $this->grouped($from, $to, $settledBelow, fn (Builder $q) => $this->onlyBase($q));
    }

    public function vatBaseTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        $query = $this->scoped($from, $to, $settledBelow);
        $this->onlyBase($query);

        return Rounding::toIntExact((string) ($query->selectRaw(self::SIGNED_HUF.' as net')->value('net') ?? '0'));
    }

    public function otherRevenue(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        $movement = $this->journal->trialBalance($from, $to, $settledBelow);

        // What each account contributes to the base, entry by entry.
        $query = $this->scoped($from, $to, $settledBelow);
        $this->onlyBase($query);
        $inBase = [];

        foreach ($query->selectRaw('journal_lines.account_code as account, '.self::SIGNED_HUF.' as net')->groupBy('journal_lines.account_code')->get() as $row) {
            $inBase[(string) $row->account] = Rounding::toIntExact((string) $row->net);
        }

        $advance = $this->advanceTaxedAccounts();
        $lines = [];

        $accounts = $this->database->connection()->table('ledger_accounts')
            ->where('type', 'revenue')->orderBy('code')->get(['code', 'name']);

        foreach ($accounts as $account) {
            $code = (string) $account->code;
            $row = $movement[$code] ?? null;

            if ($row === null) {
                continue;
            }

            $remainder = ($row['credit'] - $row['debit']) - ($inBase[$code] ?? 0);

            if ($remainder === 0) {
                continue;
            }

            $lines[] = new AccountMovement(
                $code,
                (string) $account->name,
                $remainder,
                in_array($code, $advance, true) ? AccountMovement::ADVANCE_TAXED : AccountMovement::OTHER,
            );
        }

        return $lines;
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

    /** Credits positive, debits negative, in the forint column fixed at posting. */
    private const SIGNED_HUF = 'sum(case when journal_lines.credit_minor > 0 then journal_lines.huf_amount_minor
                         else -journal_lines.huf_amount_minor end)';

    /**
     * Limits a lines-and-entries query to the VAT base: for every posting rule
     * that moves the output VAT account, the lines on that rule's net account(s),
     * in the entries that rule booked (told by the entry's description, which is
     * the rule's own). A rule whose net role is not the supply's own (a recovery's
     * `recovered_net`) counts only in an entry that carries a VAT line too.
     */
    private function onlyBase(Builder $query): Builder
    {
        $rules = $this->vatRules();

        return $query->where(function (Builder $any) use ($rules): void {
            if ($rules === []) {
                $any->whereRaw('false');

                return;
            }

            foreach ($rules as $rule) {
                $any->orWhere(function (Builder $one) use ($rule): void {
                    $one->where('journal_entries.description', $rule['description'])
                        ->whereIn('journal_lines.account_code', $rule['accounts']);

                    if ($rule['conditional']) {
                        $one->whereExists(fn (Builder $vat) => $vat->selectRaw('1')->from('journal_lines as vat_line')
                            ->whereColumn('vat_line.journal_entry_id', 'journal_entries.id')
                            ->where('vat_line.account_code', self::OUTPUT_VAT));
                    }
                });
            }
        });
    }

    /**
     * The booking rules that move the output VAT account, from the configuration.
     *
     * @return list<array{description: string, accounts: list<string>, conditional: bool}>
     */
    private function vatRules(): array
    {
        $rules = [];

        foreach ($this->mappings() as $mapping) {
            $lines = $mapping['lines'];

            if (! in_array(self::OUTPUT_VAT, array_column($lines, 'account'), true)) {
                continue;
            }

            $accounts = [];
            $conditional = true;

            foreach ($lines as $line) {
                if ($line['account'] !== self::OUTPUT_VAT && preg_match(self::NET_ROLE, $line['amount']) === 1) {
                    $accounts[$line['account']] = true;
                    $conditional = $conditional && ! in_array($line['amount'], self::SUPPLY_ROLES, true);
                }
            }

            if ($accounts !== []) {
                $rules[] = [
                    'description' => $mapping['description'],
                    'accounts' => array_map('strval', array_keys($accounts)),
                    'conditional' => $conditional,
                ];
            }
        }

        return $rules;
    }

    /**
     * The revenue accounts credited out of a base account by a rule that moves no
     * VAT: tokens consumed or expired book the voucher liability (a base account,
     * its VAT paid at the sale) to revenue — revenue that was taxed in advance.
     *
     * @return list<string>
     */
    private function advanceTaxedAccounts(): array
    {
        $base = [];

        foreach ($this->vatRules() as $rule) {
            foreach ($rule['accounts'] as $account) {
                $base[$account] = true;
            }
        }

        $revenue = $this->database->connection()->table('ledger_accounts')
            ->where('type', 'revenue')->pluck('code')->map(fn (mixed $c): string => (string) $c)->all();

        $advance = [];

        foreach ($this->mappings() as $mapping) {
            $accounts = array_column($mapping['lines'], 'account');

            if (in_array(self::OUTPUT_VAT, $accounts, true)) {
                continue;
            }

            $drawsOnBase = false;

            foreach ($mapping['lines'] as $line) {
                $drawsOnBase = $drawsOnBase || ($line['side'] === 'debit' && isset($base[$line['account']]));
            }

            if (! $drawsOnBase) {
                continue;
            }

            foreach ($mapping['lines'] as $line) {
                if ($line['side'] === 'credit' && in_array($line['account'], $revenue, true)) {
                    $advance[$line['account']] = true;
                }
            }
        }

        return array_map('strval', array_keys($advance));
    }

    /**
     * Every booking rule of the configuration, flattened.
     *
     * @return list<array{description: string, lines: list<array{account: string, side: string, amount: string}>}>
     */
    private function mappings(): array
    {
        $out = [];

        /** @var array<string, array<string, mixed>> $groups */
        $groups = Config::get('ventpay.ledger.mappings', []);

        foreach ($groups as $events) {
            foreach ($events as $mapping) {
                if (! is_array($mapping) || ! isset($mapping['description'], $mapping['lines'])) {
                    continue;
                }

                $lines = [];

                foreach ($mapping['lines'] as $line) {
                    if (is_array($line) && isset($line['account'], $line['side'], $line['amount'])) {
                        $lines[] = ['account' => (string) $line['account'], 'side' => (string) $line['side'], 'amount' => (string) $line['amount']];
                    }
                }

                $out[] = ['description' => (string) $mapping['description'], 'lines' => $lines];
            }
        }

        return $out;
    }

    /** Lines and entries inside the window and the horizon. */
    private function scoped(Carbon $from, Carbon $to, ?int $settledBelow): Builder
    {
        $settledBelow ??= $this->journal->settledBelow();

        return $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.occurred_at', '>=', $from)
            ->where('journal_entries.occurred_at', '<', $to)
            ->where(fn (Builder $q) => DatabaseJournal::settled($q, $settledBelow, 'journal_entries'));
    }

    /**
     * @param  callable(Builder): mixed  $accounts
     * @return list<DocumentPosting>
     */
    private function grouped(Carbon $from, Carbon $to, ?int $settledBelow, callable $accounts): array
    {
        $query = $this->scoped($from, $to, $settledBelow);

        $accounts($query);

        $rows = $query
            ->selectRaw('journal_entries.billing_document_id as document, '.self::SIGNED_HUF.' as net')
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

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
        $postings = $this->grouped($from, $to, $settledBelow, fn (Builder $q) => $this->onlyBase($q));
        $adjust = $this->reversalAdjustments($from, $to, $settledBelow)['adjust'];

        if ($adjust === []) {
            return $postings;
        }

        $byDocument = [];

        foreach ($postings as $posting) {
            $byDocument[$posting->documentId ?? ''] = $posting->hufMinor;
        }

        foreach ($adjust as $documentId => $amount) {
            $byDocument[$documentId] = ($byDocument[$documentId] ?? 0) + $amount;
        }

        // The same order as the grouped query: by id, the entries without a document last.
        uksort($byDocument, fn (string|int $a, string|int $b): int => ((string) $a === '' ? 1 : 0) <=> ((string) $b === '' ? 1 : 0) ?: strcmp((string) $a, (string) $b));

        $out = [];

        foreach ($byDocument as $documentId => $amount) {
            $out[] = new DocumentPosting((string) $documentId === '' ? null : (string) $documentId, $amount);
        }

        return $out;
    }

    public function vatBaseUndeterminable(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        $flagged = array_merge(
            $this->reversalAdjustments($from, $to, $settledBelow)['undeterminable'],
            $this->unknownVatMovements($from, $to, $settledBelow),
        );
        $flagged = array_values(array_unique($flagged));
        sort($flagged);

        return $flagged;
    }

    /**
     * The documents whose output VAT moved in an entry NO known rule booked:
     * not a VAT rule (its net line gives the base) and not a reversal rule. A
     * manual posting, `reverse()` and a description that matches nothing land
     * here — counting their VAT as VAT without a base, silently, is the error.
     *
     * @return list<string>
     */
    private function unknownVatMovements(Carbon $from, Carbon $to, ?int $settledBelow): array
    {
        $known = array_column($this->vatRules(), 'description');

        foreach ($this->mappings() as $mapping) {
            if ($mapping['writtenOffBy'] !== null) {
                $known[] = $mapping['description'];
            }
        }

        return $this->scoped($from, $to, $settledBelow)
            ->where('journal_lines.account_code', self::OUTPUT_VAT)
            ->whereNotIn('journal_entries.description', array_values(array_unique($known)))
            ->distinct()->pluck('journal_entries.billing_document_id')
            ->map(fn (mixed $id): string => $id === null ? self::NO_DOCUMENT : (string) $id)
            ->unique()->values()->all();
    }

    public function vatBaseTotal(Carbon $from, Carbon $to, ?int $settledBelow = null): int
    {
        $query = $this->scoped($from, $to, $settledBelow);
        $this->onlyBase($query);

        $entries = Rounding::toIntExact((string) ($query->selectRaw(self::SIGNED_HUF.' as net')->value('net') ?? '0'));

        return $entries + array_sum($this->reversalAdjustments($from, $to, $settledBelow)['adjust']);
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

    /**
     * The base side of a VAT reversal on a written-off receivable.
     *
     * Reversing VAT (`vat_reversed`: Dr 2100) takes the written-off net out of
     * the base, as the recovery later brings both back. The net is the one the
     * write-off rule (`base_written_off_by`) booked on the same document.
     * It is only exact — and only then adjusted — when the document has ONE
     * reversal, it reverses the document's WHOLE outstanding VAT (the 2100
     * pool of its supply entries) and a write-off net exists. Anything else
     * is flagged, not guessed: the ratio between a partial reversal and the
     * written-off net is not in the ledger.
     *
     * @return array{adjust: array<string, int>, undeterminable: list<string>}
     */
    private function reversalAdjustments(Carbon $from, Carbon $to, ?int $settledBelow): array
    {
        $result = ['adjust' => [], 'undeterminable' => []];
        $mappings = $this->mappings();

        foreach ($mappings as $reversal) {
            if ($reversal['writtenOffBy'] === null) {
                continue;
            }

            $writeOff = null;

            foreach ($mappings as $candidate) {
                if ($candidate['group'] === $reversal['group'] && $candidate['event'] === $reversal['writtenOffBy']) {
                    $writeOff = $candidate;
                }
            }

            $netAccounts = [];

            foreach ($writeOff['lines'] ?? [] as $line) {
                // The loss side only: the write-off also credits the receivable by the same net.
                if ($line['side'] === 'debit' && preg_match(self::NET_ROLE, $line['amount']) === 1) {
                    $netAccounts[] = $line['account'];
                }
            }

            $documents = $this->scoped($from, $to, $settledBelow)
                ->where('journal_entries.description', $reversal['description'])
                ->whereNotNull('journal_entries.billing_document_id')
                ->distinct()->pluck('journal_entries.billing_document_id')
                ->map(fn (mixed $id): string => (string) $id)->all();

            if ($documents === []) {
                continue;
            }

            $always = Carbon::createFromTimestampUTC(0);

            // Per document, everything up to the end of the window.
            $reversals = $this->scoped($always, $to, $settledBelow)
                ->whereIn('journal_entries.billing_document_id', $documents)
                ->where('journal_entries.description', $reversal['description'])
                ->where('journal_lines.account_code', self::OUTPUT_VAT)
                ->selectRaw('journal_entries.billing_document_id as document, count(distinct journal_entries.id) as entries, -'.self::SIGNED_HUF.' as reversed')
                ->groupBy('journal_entries.billing_document_id')->get()->keyBy(fn (object $r): string => (string) $r->document);

            $pool = $this->scoped($always, $to, $settledBelow)
                ->whereIn('journal_entries.billing_document_id', $documents)
                ->where('journal_lines.account_code', self::OUTPUT_VAT)
                ->whereIn('journal_entries.description', array_column(array_filter($this->vatRules(), fn (array $r): bool => ! $r['conditional']), 'description'))
                ->selectRaw('journal_entries.billing_document_id as document, '.self::SIGNED_HUF.' as pool')
                ->groupBy('journal_entries.billing_document_id')->get()->keyBy(fn (object $r): string => (string) $r->document);

            $writtenOff = $writeOff === null || $netAccounts === [] ? collect() : $this->scoped($always, $to, $settledBelow)
                ->whereIn('journal_entries.billing_document_id', $documents)
                ->where('journal_entries.description', $writeOff['description'])
                ->whereIn('journal_lines.account_code', $netAccounts)
                ->selectRaw('journal_entries.billing_document_id as document, -'.self::SIGNED_HUF.' as net')
                ->groupBy('journal_entries.billing_document_id')->get()->keyBy(fn (object $r): string => (string) $r->document);

            foreach ($documents as $document) {
                $entries = (int) ($reversals[$document]->entries ?? 0);
                $reversed = Rounding::toIntExact((string) ($reversals[$document]->reversed ?? '0'));
                $outstanding = Rounding::toIntExact((string) ($pool[$document]->pool ?? '0'));
                $net = Rounding::toIntExact((string) ($writtenOff[$document]->net ?? '0'));

                if ($entries === 1 && $reversed > 0 && $reversed === $outstanding && $net > 0) {
                    $result['adjust'][$document] = ($result['adjust'][$document] ?? 0) - $net;
                } else {
                    $result['undeterminable'][] = $document;
                }
            }
        }

        $result['undeterminable'] = array_values(array_unique($result['undeterminable']));
        sort($result['undeterminable']);

        return $result;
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
     * @return list<array{group: string, event: string, description: string, writtenOffBy: ?string, lines: list<array{account: string, side: string, amount: string}>}>
     */
    private function mappings(): array
    {
        $out = [];

        /** @var array<string, array<string, mixed>> $groups */
        $groups = Config::get('ventpay.ledger.mappings', []);

        foreach ($groups as $group => $events) {
            foreach ($events as $event => $mapping) {
                if (! is_array($mapping) || ! isset($mapping['description'], $mapping['lines'])) {
                    continue;
                }

                $lines = [];

                foreach ($mapping['lines'] as $line) {
                    if (is_array($line) && isset($line['account'], $line['side'], $line['amount'])) {
                        $lines[] = ['account' => (string) $line['account'], 'side' => (string) $line['side'], 'amount' => (string) $line['amount']];
                    }
                }

                $out[] = [
                    'group' => (string) $group,
                    'event' => (string) $event,
                    'description' => (string) $mapping['description'],
                    'writtenOffBy' => isset($mapping['base_written_off_by']) ? (string) $mapping['base_written_off_by'] : null,
                    'lines' => $lines,
                ];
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

<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure\Query;

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\JournalEntryRow;
use App\Modules\Ledger\Domain\Query\JournalLineRow;
use App\Modules\Ledger\Domain\Query\JournalPage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The ledger's read side, paged by the entry sequence.
 *
 * The cursor is the sequence, not the timestamp and not an offset. The
 * timestamp cannot answer "what comes next" — `timestampsTz()` has precision
 * zero, so two entries posted in the same second are indistinguishable by it,
 * and a page boundary that lands between them either repeats one or drops one.
 * The sequence is monotonic and gapless per tenant, which is exactly what a
 * cursor needs.
 */
final readonly class DatabaseJournal implements Journal
{
    private const MAX_LIMIT = 200;

    public function __construct(private DatabaseManager $database) {}

    public function page(?string $cursor, int $limit, ?Carbon $from = null, ?Carbon $to = null): JournalPage
    {
        $limit = max(1, min($limit, self::MAX_LIMIT));

        $query = $this->entries()
            ->when($from !== null, fn ($q) => $q->where('occurred_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('occurred_at', '<', $to))
            ->orderBy('sequence');

        if ($cursor !== null) {
            $query->where('sequence', '>', self::decode($cursor));
        }

        // One more than asked for: that is how the page knows whether there is
        // a next one WITHOUT a second count query, which over an append-only
        // table would answer about a different moment anyway.
        $rows = $query->limit($limit + 1)->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $lines = $this->linesFor($rows->pluck('id')->all());

        $entries = $rows->map(fn (object $row): JournalEntryRow => new JournalEntryRow(
            id: (string) $row->id,
            sequence: (int) $row->sequence,
            occurredAt: Carbon::parse((string) $row->occurred_at),
            description: (string) $row->description,
            currency: (string) $row->currency,
            totalMinor: (int) $row->total_minor,
            manual: (bool) $row->manual,
            reversesEntryId: $row->reverses_entry_id === null ? null : (string) $row->reverses_entry_id,
            lines: $lines[(string) $row->id] ?? [],
        ))->values()->all();

        $last = $rows->last();

        return new JournalPage(
            entries: $entries,
            nextCursor: $hasMore && $last !== null ? self::encode((int) $last->sequence) : null,
        );
    }

    public function trialBalance(?Carbon $from = null, ?Carbon $to = null): array
    {
        $rows = $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->when($from !== null, fn ($q) => $q->where('journal_entries.occurred_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('journal_entries.occurred_at', '<', $to))
            ->selectRaw('journal_lines.account_code,
                sum(case when journal_lines.debit_minor > 0 then journal_lines.huf_amount_minor else 0 end) as debit,
                sum(case when journal_lines.credit_minor > 0 then journal_lines.huf_amount_minor else 0 end) as credit')
            ->groupBy('journal_lines.account_code')
            ->orderBy('journal_lines.account_code')
            ->get();

        $balance = [];

        foreach ($rows as $row) {
            $balance[trim((string) $row->account_code)] = [
                'debit' => (int) $row->debit,
                'credit' => (int) $row->credit,
            ];
        }

        return $balance;
    }

    /**
     * @param  list<string>  $entryIds
     * @return array<string, list<JournalLineRow>>
     */
    private function linesFor(array $entryIds): array
    {
        if ($entryIds === []) {
            return [];
        }

        $lines = [];

        $rows = $this->database->connection()
            ->table('journal_lines')
            ->whereIn('journal_entry_id', $entryIds)
            ->orderBy('journal_entry_id')
            ->orderBy('line_number')
            ->get();

        foreach ($rows as $row) {
            $lines[(string) $row->journal_entry_id][] = new JournalLineRow(
                accountCode: trim((string) $row->account_code),
                debitMinor: (int) $row->debit_minor,
                creditMinor: (int) $row->credit_minor,
                currency: (string) $row->currency,
                hufAmountMinor: (int) $row->huf_amount_minor,
            );
        }

        return $lines;
    }

    private function entries(): Builder
    {
        return $this->database->connection()->table('journal_entries');
    }

    /**
     * Opaque on purpose: a cursor that reads as a row number invites a caller
     * to compute the next one, and then a page boundary becomes their bug.
     */
    private static function encode(int $sequence): string
    {
        return rtrim(strtr(base64_encode('seq:'.$sequence), '+/', '-_'), '=');
    }

    private static function decode(string $cursor): int
    {
        $decoded = base64_decode(strtr($cursor, '-_', '+/'), true);

        if ($decoded === false || ! str_starts_with($decoded, 'seq:')) {
            throw new InvalidArgumentException('That cursor did not come from here.');
        }

        $sequence = substr($decoded, 4);

        if (! ctype_digit($sequence)) {
            throw new InvalidArgumentException('That cursor did not come from here.');
        }

        return (int) $sequence;
    }
}

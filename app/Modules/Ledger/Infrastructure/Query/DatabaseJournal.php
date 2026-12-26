<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure\Query;

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Query\InvalidJournalCursor;
use App\Modules\Ledger\Domain\Query\JournalEntryRow;
use App\Modules\Ledger\Domain\Query\JournalLineRow;
use App\Modules\Ledger\Domain\Query\JournalPage;
use App\Modules\Platform\Domain\Money\Rounding;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The ledger's read side, paged by the entry sequence.
 *
 * The cursor is the sequence, not the timestamp and not an offset. The
 * timestamp cannot answer "what comes next" — `timestampsTz()` has precision
 * zero, so two entries posted in the same second are indistinguishable by it,
 * and a page boundary that lands between them either repeats one or drops one.
 * The sequence is monotonic, which is all a cursor needs. It is NOT gapless
 * and not per tenant: one global counter serves every tenant, and a rolled
 * back transaction leaves a hole. Nothing here relies on either, and the
 * number is not published — the gaps would count what other tenants booked.
 */
final readonly class DatabaseJournal implements Journal
{
    private const MAX_LIMIT = 200;

    public function __construct(private DatabaseManager $database) {}

    public function settledBelow(): int
    {
        /** @var object{xmin: int|string} $row */
        $row = $this->database->connection()
            ->selectOne('select pg_snapshot_xmin(pg_current_snapshot())::text::bigint as xmin');

        // The same range check as everywhere else. Unreachable in practice —
        // it needs about two billion wraparounds — but a saturating `(int)`
        // is exactly the shape that hid a wrong number once already.
        return Rounding::toIntExact((string) $row->xmin);
    }

    public function page(
        ?string $cursor,
        int $limit,
        ?Carbon $from = null,
        ?Carbon $to = null,
        ?int $settledBelow = null,
    ): JournalPage {
        $limit = max(1, min($limit, self::MAX_LIMIT));
        $settledBelow ??= $this->settledBelow();

        $query = $this->entries()
            ->when($from !== null, fn ($q) => $q->where('occurred_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('occurred_at', '<', $to))
            ->where(fn (Builder $q) => $this->settled($q, $settledBelow))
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
            bookedLateFrom: $row->booked_late_from === null ? null : Carbon::parse((string) $row->booked_late_from),
        ))->values()->all();

        $last = $rows->last();

        return new JournalPage(
            entries: $entries,
            nextCursor: $hasMore && $last !== null ? self::encode((int) $last->sequence) : null,
        );
    }

    public function withheld(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): bool
    {
        $settledBelow ??= $this->settledBelow();

        return $this->entries()
            ->when($from !== null, fn ($q) => $q->where('occurred_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('occurred_at', '<', $to))
            ->whereNot(fn (Builder $q) => $this->settled($q, $settledBelow))
            ->exists();
    }

    public function revenueByDay(Carbon $from, Carbon $to, ?int $settledBelow = null): array
    {
        $settledBelow ??= $this->settledBelow();

        $rows = $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('ledger_accounts', 'ledger_accounts.code', '=', 'journal_lines.account_code')
            ->where('ledger_accounts.type', 'revenue')
            ->where('journal_entries.occurred_at', '>=', $from)
            ->where('journal_entries.occurred_at', '<', $to)
            ->where(fn (Builder $q) => $this->settled($q, $settledBelow, 'journal_entries'))
            ->selectRaw("to_char(journal_entries.occurred_at at time zone 'UTC', 'YYYY-MM-DD') as day,
                sum(case when journal_lines.credit_minor > 0 then journal_lines.huf_amount_minor
                         else -journal_lines.huf_amount_minor end) as net")
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $days = [];

        foreach ($rows as $row) {
            $days[(string) $row->day] = Rounding::toIntExact((string) $row->net);
        }

        return $days;
    }

    public function trialBalance(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): array
    {
        $settledBelow ??= $this->settledBelow();

        $rows = $this->database->connection()
            ->table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->when($from !== null, fn ($q) => $q->where('journal_entries.occurred_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('journal_entries.occurred_at', '<', $to))
            // The same horizon as the pages. Otherwise the balance would
            // describe a set the pages do not cover, and `balances` would be
            // answering about entries the reader never receives.
            ->where(fn (Builder $q) => $this->settled($q, $settledBelow, 'journal_entries'))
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

    /**
     * Rows whose writing transaction is no longer in flight.
     *
     * `sequence` is assigned by `nextval` at INSERT; a row becomes visible at
     * COMMIT. A slower transaction takes a LOWER sequence and appears LATER,
     * so a reader paging by sequence can pass the place where it belongs and
     * never come back — measured with two connections, an entry that no page
     * ever returned. In a ledger export that is missing money, and nothing in
     * the response says so.
     *
     * Below `pg_snapshot_xmin` means: no transaction still running is old
     * enough to have written this row. Such a set cannot grow behind the
     * reader.
     *
     * Two exceptions, both deliberate. A null `xact_id` predates the column,
     * and those entries committed long ago. And a row written by the READER'S
     * OWN transaction is visible to it and settled from its point of view —
     * without that, a caller that posts and then exports in one transaction
     * would not see what it just wrote, and every test in this suite runs
     * inside one.
     */
    public static function settled(Builder $query, int $settledBelow, string $table = 'journal_entries'): void
    {
        $query->whereNull($table.'.xact_id')
            ->orWhere($table.'.xact_id', '<', $settledBelow)
            // Above this snapshot's xmax and yet VISIBLE. For a row written
            // by somebody ELSE that is impossible: a visible row's writer has
            // finished, so its id is below `latestCompletedXid`, and xmax is
            // one above that. So such a row came from another cluster — a
            // restore from a dump, a logical migration — where the counter
            // started again from zero and every restored row looks like the
            // far future. Without this arm a restored ledger reports no
            // entries and an empty trial balance, and `balances` answers true
            // because nothing does equal nothing: the response would say the
            // books are empty and in order.
            //
            // ONE local case reaches it too: this transaction's OWN rows. Its
            // id is above xmax precisely because it has not finished. That
            // changes nothing — the next arm admits them anyway — but anybody
            // "tightening" this one to exclude own rows would silently break
            // reading inside a transaction, which is how the entire test suite
            // runs.
            ->orWhereRaw($table.'.xact_id >= pg_snapshot_xmax(pg_current_snapshot())::text::bigint')
            // Own rows, again: redundant against the arm above, and kept as
            // a net — the arm above rests on a Postgres invariant, this one
            // states the intention directly.
            //
            // `coalesce`, because `pg_current_xact_id_if_assigned()` is NULL
            // in a read-only transaction, and `x = NULL` is NULL rather than
            // false. Negated for the withheld check the NULL survives, the
            // whole predicate answers neither yes nor no, and a stuck export
            // would have reported itself complete.
            ->orWhereRaw($table.'.xact_id = coalesce(pg_current_xact_id_if_assigned()::text::bigint, -1)');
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
            throw new InvalidJournalCursor('That cursor did not come from here.');
        }

        $sequence = substr($decoded, 4);

        if (! ctype_digit($sequence)) {
            throw new InvalidJournalCursor('That cursor did not come from here.');
        }

        return (int) $sequence;
    }
}

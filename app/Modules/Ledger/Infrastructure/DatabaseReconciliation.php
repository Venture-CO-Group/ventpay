<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Contracts\ReconciliationReadout;
use App\Modules\Ledger\Domain\Reconciliation\MonthNotReconciled;
use App\Modules\Ledger\Domain\Reconciliation\MonthReconciliation;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationDiagnostics;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationFinding;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationItemType;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationOutcome;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationResult;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationRunRow;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransaction;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Support\Logging\SafeReason;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Specifikáció 14.5, and the shortest description of it is what it refuses to
 * do: it finds differences and writes them down, and it never fixes one.
 *
 * The temptation is real — most differences have an obvious cause, and a
 * correcting entry would make the list empty. But a correction written by the
 * thing that found the difference explains nothing and removes the evidence,
 * and next month opens on a figure that agrees with itself for no reason. So
 * the row stays, and stays open, until a person writes down why.
 */
final readonly class DatabaseReconciliation implements Reconciliation, ReconciliationReadout
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private ProviderLedger $providerLedger,
        private SettledMovements $movements,
        private Ledger $ledger,
        private AuditLog $audit,
        private Outbox $outbox,
        private CurrentActor $actors,
        private Currencies $currencies,
        private Tenants $tenantRecords,
        private GatewayObjectOwners $owners,
    ) {}

    public function run(Carbon $from, Carbon $until, Currency $currency): ReconciliationOutcome
    {
        // The deployment's configured gateway, whose ledger this reconciles.
        $provider = app(GatewayProviders::class)->configured();

        // To UTC before anything stores or compares them. A Carbon carrying a
        // tenant's offset is written to `timestamptz` through the connection's
        // format, which drops the offset — so a window given as local midnight
        // came back an hour later as an instant, and the coverage check then
        // found a hole at the start of every month it was supposed to pass.
        $from = $from->copy()->utc();
        $until = $until->copy()->utc();

        $this->assertWindowOpen($from, $until);

        try {
            $transactions = $this->providerLedger->between($from, $until);
        } catch (Throwable $e) {
            // A failed run leaves a row saying so. Without one there is no
            // difference between a window nobody reconciled and a window that
            // came back clean — and close() would grant the month on the
            // strength of the second reading of the first.
            try {
                $this->recordFailure($provider, $from, $until, $currency, SafeReason::of($e));
            } catch (Throwable $recording) {
                // The month closed while the provider was not answering. The
                // outage is what the caller has to hear about; a "the month is
                // closed" error thrown from the recording would replace it
                // with the wrong story, in exactly the race the check exists
                // for.
                Log::error('A failed reconciliation run could not be recorded.', [
                    'window' => $from->toIso8601String().'/'.$until->toIso8601String(),
                    'currency' => $currency->code,
                    // Both, in one place. The recording error is why there is
                    // no row; the original is what actually went wrong, and an
                    // operator reading only the first would chase the wrong
                    // thing.
                    'reason' => SafeReason::of($recording),
                    'original' => SafeReason::of($e),
                ]);
            }

            throw $e;
        }

        [$mine, $foreign, $unattributed] = $this->attribute($transactions, $provider);
        $recorded = $this->movements->between($from, $until, $currency);

        $findings = $this->compare($mine, $recorded, $currency);

        $providerTotal = $this->totalOf($mine, $currency);
        $recordedTotal = $this->totalRecorded($recorded, $currency);
        $ledgerTotal = $this->ledgerTotal($currency);

        $runId = $this->recordRun(
            $provider, $from, $until, $currency, $providerTotal, $recordedTotal, $ledgerTotal, $findings
        );

        return new ReconciliationOutcome(
            result: new ReconciliationResult(
                runId: $runId,
                providerTotal: $providerTotal,
                recordedTotal: $recordedTotal,
                ledgerTotal: $ledgerTotal,
                findings: $this->findingsOf($runId),
            ),
            // Not logged here. The list is the same for every tenant that runs
            // over the same window, so a log line per tenant is two hundred
            // identical entries a night — which is how a job's most alarming
            // signal teaches everybody to ignore it. The command says it once.
            diagnostics: new ReconciliationDiagnostics(
                $foreign,
                $unattributed,
                $this->providerLedger->unreadableIn($from, $until),
            ),
        );
    }

    /**
     * Splits the provider's ledger three ways: ours, another tenant's, and
     * nobody's.
     *
     * One provider account serves every tenant (HUMAN-QUEUE #22), so the list
     * that comes back is the whole platform's. Compared against one tenant's
     * records without this, every other tenant's payment lands in *this*
     * tenant's findings as a missing event — a reference from one customer's
     * account written into another's reconciliation, which a person then has
     * to read and explain before the month can close. The tenancy boundary
     * does not catch it, because the row is legitimately this tenant's row.
     *
     * @param  list<BalanceTransaction>  $transactions
     * @return array{0: list<BalanceTransaction>, 1: int, 2: list<string>}
     */
    private function attribute(array $transactions, string $provider): array
    {
        $mine = [];
        $foreign = 0;
        $unattributed = [];
        $tenantId = $this->tenants->id();

        // One query for the whole ledger, not one per movement. The list is
        // the platform's, so asking row by row is a single-row lookup for
        // every movement of every tenant, every night.
        //
        // Not covered by a test, and deliberately: batched and unbatched give
        // the same answers, so a test could only assert the query count back
        // to this line rather than anything the reconciliation does.
        $owners = $this->owners->findMany($provider, array_values(array_filter(
            array_map(
                fn (BalanceTransaction $transaction): ?string => $transaction->type->expectsOurRecord()
                    ? $transaction->sourceReference
                    : null,
                $transactions,
            ),
            // Explicit, so the filter says what it means: without a callback
            // it would also drop an empty-string reference, which is a
            // different thing from an absent one.
            fn (?string $reference): bool => $reference !== null,
        )));

        foreach ($transactions as $transaction) {
            if (! $transaction->type->expectsOurRecord()) {
                // A payout moves money from the provider's balance to our
                // bank; there is no payment of ours behind it, and asking who
                // owns it would report every payout as unattributed.
                continue;
            }

            $reference = $transaction->sourceReference;

            if ($reference === null) {
                $unattributed[] = $transaction->reference;

                continue;
            }

            $owner = $owners[$reference] ?? null;

            if ($owner === null) {
                $unattributed[] = $reference;

                continue;
            }

            if ($owner->tenantId !== $tenantId) {
                $foreign++;

                continue;
            }

            $mine[] = $transaction;
        }

        return [$mine, $foreign, $unattributed];
    }

    public function explain(string $itemId, string $explanation, string $explainedBy): void
    {
        $text = trim($explanation);

        if ($text === '') {
            // An explanation is the one thing in this flow that cannot be
            // generated, and whitespace is the shape a generated one takes.
            throw new InvalidArgumentException(
                'A reconciliation item is explained in words, and an empty explanation is not an explanation.'
            );
        }

        if (trim($explainedBy) === '') {
            throw new InvalidArgumentException('An explanation belongs to a person, and this one names nobody.');
        }

        $now = Date::now();

        $moved = $this->items()
            ->where('id', $itemId)
            // Only an open one. Re-explaining a settled item would rewrite
            // somebody else's account of it, and the first account is the one
            // the close was granted on.
            ->where('state', 'open')
            ->update([
                'state' => 'explained',
                'explanation' => $text,
                'explained_by' => $explainedBy,
                'explained_at' => $now,
                'updated_at' => $now,
            ]);

        if ($moved === 0) {
            throw new InvalidArgumentException(
                "Reconciliation item {$itemId} is not open, or does not belong to this tenant."
            );
        }

        $this->audit->record(
            action: 'reconciliation.explained',
            resourceType: 'reconciliation_item',
            resourceId: $itemId,
            actor: $this->actors->actor(),
            changes: ['explained_by' => $explainedBy],
        );
    }

    public function close(int $year, int $month, string $closedBy): void
    {
        $this->assertMonth($year, $month);

        if (trim($closedBy) === '') {
            throw new InvalidArgumentException('A close is a person\'s act, and this one names nobody.');
        }

        [$start, $end] = $this->monthWindow($year, $month);

        $open = $this->items()
            ->join('reconciliation_runs', 'reconciliation_runs.id', '=', 'reconciliation_items.reconciliation_run_id')
            ->where('reconciliation_items.state', 'open')
            // Any run whose window overlaps the month. Not "starts in": a
            // daily run on the last day of March ends in April, and the items
            // it found are March's.
            ->where('reconciliation_runs.period_start', '<', $end)
            ->where('reconciliation_runs.period_end', '>', $start)
            ->count();

        if ($open > 0) {
            // Before any write. A close that partially happened is worse than
            // one that did not.
            throw MonthNotReconciled::with($year, $month, $open);
        }

        $this->assertCovered($year, $month, $start, $end);

        $this->database->connection()->transaction(function () use ($year, $month, $closedBy): void {
            // INSIDE the transaction, and behind the lock. Outside it this is
            // a check-then-act: the guard reads, a concurrent reopening of an
            // earlier month commits, and the insert lands anyway.
            $this->serialiseOnPeriods($this->database->connection());

            $this->assertNothingEarlierIsReopened($year, $month);

            $now = Date::now();
            $this->table('accounting_periods')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'year' => $year,
                'month' => $month,
                'closed_at' => $now,
                'closed_by' => $closedBy,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'accounting_period.closed',
                resourceType: 'accounting_period',
                resourceId: sprintf('%04d-%02d', $year, $month),
                actor: $this->actors->actor(),
                changes: ['closed_by' => $closedBy],
            );
        });
    }

    public function reopen(int $year, int $month, string $reason, string $reopenedBy): void
    {
        $this->assertMonth($year, $month);

        if (trim($reason) === '') {
            throw new InvalidArgumentException(
                'Reopening a closed month needs a reason: the trail has to say why the close was wrong.'
            );
        }

        if (trim($reopenedBy) === '') {
            throw new InvalidArgumentException(
                'Reopening a closed month needs to say who decided it.'
            );
        }

        if ($this->database->connection()->transactionLevel() > 0) {
            // This method commits on a SECOND connection. Called from inside
            // a caller's transaction, a rollback would take back the audit
            // line and leave the reopening standing — a month open with no
            // trail, which is the one outcome this whole feature exists to
            // prevent. The tests had to be moved to a committing file for the
            // same reason; a future admin controller or job will not know
            // that, so it is said here instead of discovered there.
            throw new RuntimeException(
                'reopen() commits on the owner connection and cannot take part in a caller\'s transaction.'
            );
        }

        $tenantId = $this->tenants->id();

        // ON THE OWNER CONNECTION, because the application role has no
        // `update` on this table and the owner decided it keeps none
        // (HUMAN-QUEUE #33). The cost is that the write and the audit line are
        // in two transactions on two connections, and it is paid in the safe
        // direction: the reopening goes FIRST, so a process that dies in the
        // gap leaves a month whose row already says who reopened it, why, and
        // when — the columns ARE the record, and the audit line is the index
        // into it. The other order would leave an audit line about something
        // that did not happen.
        $moved = $this->database->connection('pgsql_owner')->transaction(
            function () use ($tenantId, $year, $month, $reason, $reopenedBy): int {
                $owner = $this->database->connection('pgsql_owner');

                // `force row level security` applies to a table's owner, and
                // the tenant variable lives on the application connection —
                // so without this the policy would compare against null and
                // nothing would match.
                //
                // BUT IT IS NOT WHAT KEEPS THIS TENANT-SAFE, and the
                // difference matters: a SUPERUSER bypasses row level security
                // entirely, FORCE included, and the owner role is one in
                // development. Measured — removing this line leaves every
                // test green. So the tenant predicate below is written out by
                // hand and is the actual isolation here; this line is what
                // makes the write correct on a deployment where the owner is
                // not a superuser, which is the one production should have.
                //
                // is_local = true: it lasts for this transaction and no
                // longer, so a pooled owner connection does not carry one
                // tenant's id into the next thing that borrows it.
                $owner->statement(
                    'select set_config(?, ?, true)',
                    [(string) Config::get('ventpay.tenancy.session_variable'), $tenantId],
                );

                $this->serialiseOnPeriods($owner);

                // Read under a lock on this row, so nothing edits it between
                // the checks and the write.
                //
                // NOT a defence against the close/reopen race — that is what
                // the advisory lock above is for, and the difference is worth
                // stating because the first version of this claimed it was.
                // A row lock on MARCH stops nothing that a close of APRIL
                // does: April touches a different row, reads March with a
                // plain SELECT, which never queues behind a row lock, and
                // inserts. The second reviewer reproduced the end state —
                // April final over an open March, both commands succeeding,
                // and March with no standing close left to reopen.
                //
                // The `tenant_id` predicate is deliberate and load-bearing,
                // not belt-and-braces: see above — on this connection row
                // level security may not be applying at all.
                $standing = $owner->table('accounting_periods')
                    ->where('tenant_id', $tenantId)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->whereNull('reopened_at')
                    ->lockForUpdate()
                    ->first();

                if ($standing === null) {
                    throw new InvalidArgumentException(sprintf(
                        'Accounting month %04d-%02d is not closed, so there is nothing to reopen.', $year, $month,
                    ));
                }

                $this->assertNothingLaterIsClosed($owner, $tenantId, $year, $month);

                return $owner->table('accounting_periods')
                    ->where('id', $standing->id)
                    ->whereNull('reopened_at')
                    ->update([
                        // Inside the transaction, so the recorded moment is
                        // when the month opened and not when the operator
                        // pressed return.
                        'reopened_at' => Date::now(),
                        'reopened_by' => $reopenedBy,
                        'reopen_reason' => $reason,
                    ]);
            },
        );

        if ($moved === 0) {
            // Belt after the braces. Under the row lock taken above this is
            // effectively unreachable — and it is left in rather than dressed
            // up as the concurrency guard, which it is not.
            throw new InvalidArgumentException(
                sprintf('Accounting month %04d-%02d was reopened by somebody else first.', $year, $month)
            );
        }

        $this->audit->record(
            action: 'accounting_period.reopened',
            resourceType: 'accounting_period',
            resourceId: sprintf('%04d-%02d', $year, $month),
            actor: $this->actors->actor(),
            // The reason IS the record here. Everywhere else in this system an
            // audit line names a resource and leaves the prose out; a
            // reopening has no other artefact than its own row, and "the close
            // was wrong, because…" is the whole of what happened. It is also
            // operator-typed free text in an append-only table with no prune,
            // which `config/ventpay.php` says out loud under `retention`.
            changes: ['reopened_by' => $reopenedBy, 'reason' => $reason],
        );
    }

    public function forMonth(int $year, int $month): MonthReconciliation
    {
        // A month under way is READABLE — its report says how far it has got —
        // only the close insists that it has ended.
        if ($month < 1 || $month > 12 || $year < 2000) {
            throw new InvalidArgumentException("There is no accounting month {$year}-{$month}.");
        }

        [$start, $end] = $this->monthWindow($year, $month);

        $runs = $this->runs()
            ->where('period_start', '<', $end)
            ->where('period_end', '>', $start)
            ->orderBy('period_start')->orderBy('currency')
            ->get();

        $open = $this->items()
            ->where('state', 'open')
            ->whereIn('reconciliation_run_id', $runs->pluck('id')->all())
            ->selectRaw('reconciliation_run_id, count(*) as open')
            ->groupBy('reconciliation_run_id')
            ->pluck('open', 'reconciliation_run_id');

        $rows = [];

        foreach ($runs as $run) {
            $rows[] = new ReconciliationRunRow(
                provider: (string) $run->provider,
                periodStart: Carbon::parse((string) $run->period_start)->utc(),
                periodEnd: Carbon::parse((string) $run->period_end)->utc(),
                currency: (string) $run->currency,
                state: (string) $run->state,
                providerTotalMinor: (int) $run->provider_total_minor,
                recordedTotalMinor: (int) $run->recorded_total_minor,
                ledgerTotalMinor: $run->ledger_total_minor === null ? null : (int) $run->ledger_total_minor,
                openItems: (int) ($open[(string) $run->id] ?? 0),
            );
        }

        $reached = $this->coveredUntil($start, $end);

        return new MonthReconciliation(
            year: $year,
            month: $month,
            closed: $this->isClosed($year, $month),
            covered: $reached >= $end,
            coveredUntil: $reached > $start ? $reached : null,
            openItems: array_sum(array_map(fn (ReconciliationRunRow $r): int => $r->openItems, $rows)),
            runs: $rows,
        );
    }

    public function closedMonths(): array
    {
        return $this->table('accounting_periods')
            ->whereNull('reopened_at')
            ->orderBy('year')->orderBy('month')
            ->get(['year', 'month'])
            ->map(fn (object $row): string => sprintf('%04d-%02d', (int) $row->year, (int) $row->month))
            ->values()->all();
    }

    public function isClosed(int $year, int $month): bool
    {
        return $this->standingClose($year, $month) !== null;
    }

    /**
     * One tenant's period table, one writer at a time.
     *
     * Closing and reopening contend over a rule neither of their writes can
     * express: a close INSERTS one row while a reopening UPDATES a different
     * one, so the database sees two operations on disjoint rows and has no
     * reason to order them. Each checks the other's side and then acts, and
     * under READ COMMITTED both checks can pass on snapshots taken before the
     * other committed.
     *
     * An advisory lock is the only thing that reaches across this, because
     * the two run on DIFFERENT CONNECTIONS — the close on the application's,
     * the reopening on the owner's — and it is held to the end of whichever
     * transaction took it.
     *
     * Scoped to the tenant: two tenants closing their own months at the same
     * moment is the ordinary case and must not queue.
     *
     * TWO KEYS, not one hash of a joined string. `hashtext` returns an int4,
     * so a single-key lock puts every use in the system into one 2^32 space —
     * this feature's tenants against each other AND against whatever takes an
     * advisory lock next. The two-argument form gives the feature its own
     * namespace and leaves the tenant a full 32 bits. One collision would
     * only make two unrelated tenants' month-end operations queue for a few
     * milliseconds, so this is cheapness rather than a fix; it is here
     * because the alternative is rethinking it the day a second advisory lock
     * appears, and today there is none.
     */
    public const PERIOD_LOCK_NAMESPACE = 'ventpay:accounting_periods';

    private function serialiseOnPeriods(ConnectionInterface $connection): void
    {
        $connection->statement(
            'select pg_advisory_xact_lock(hashtext(?), hashtext(?))',
            [self::PERIOD_LOCK_NAMESPACE, $this->tenants->id()],
        );
    }

    /**
     * The close that still stands for this month, if there is one.
     *
     * On the APPLICATION connection, where row level security does the tenant
     * filtering — `ventpay_app` is neither a superuser nor `bypassrls`, so
     * the policy applies. The owner-side checks below write the predicate out
     * by hand instead, and the two shapes are not interchangeable: copied onto
     * the owner connection, this one would read every tenant's rows.
     *
     * Reopened rows are history: they say the month WAS closed, which is a
     * different statement from the month BEING closed, and every guard in
     * this class means the second one.
     */
    private function standingClose(int $year, int $month): ?string
    {
        $id = $this->table('accounting_periods')
            ->where('year', $year)
            ->where('month', $month)
            ->whereNull('reopened_at')
            ->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * No later month may be closed.
     *
     * April's close says March was final. Reopening March under it leaves
     * April standing on an endpoint that has moved, and nothing anywhere
     * saying April has to be looked at again — the books would agree with
     * themselves for no reason, which is the exact failure this whole class
     * exists to prevent. So the later month comes back first, in order, each
     * one with its own reason and its own name.
     *
     * Takes the connection because the reopening runs on the owner's: the
     * check has to see what the write will see, inside the same transaction
     * and the same lock, or it is a check of a different database.
     */
    private function assertNothingLaterIsClosed(
        ConnectionInterface $connection,
        string $tenantId,
        int $year,
        int $month,
    ): void {
        $later = $connection->table('accounting_periods')
            ->where('tenant_id', $tenantId)
            ->whereNull('reopened_at')
            // Months as a single ordered number, so a December close blocks
            // reopening the previous November and a January close blocks the
            // December before it. `year > ? or (year = ? and month > ?)` is
            // the same statement spelled so it can be got wrong.
            ->whereRaw('(year * 12 + month) > ?', [$year * 12 + $month])
            ->orderBy('year')
            ->orderBy('month')
            ->first();

        if ($later !== null) {
            throw new InvalidArgumentException(sprintf(
                'Accounting month %04d-%02d is closed, and its close rests on %04d-%02d being final. '
                .'Reopen the later month first.',
                (int) $later->year,
                (int) $later->month,
                $year,
                $month,
            ));
        }
    }

    /**
     * The mirror of the rule above, on the other side.
     *
     * `reopen()` refuses to pull a month out from under a later close. That
     * alone leaves the hole open, because the same state can be reached from
     * the other direction: reopen March while nothing later is closed, then
     * close April. April would then be final over an open March — the exact
     * arrangement the reopening guard exists to prevent — and March could no
     * longer be reopened either, because it has no standing close to reopen.
     * Two ordinary commands, no error anywhere, and no way back. The second
     * reviewer found it; the guard was one-sided.
     *
     * Only a month that was CLOSED and now stands reopened blocks this. A
     * month that was simply never closed does not: that is every month before
     * the first close, and refusing there would mean the books could never
     * start.
     */
    private function assertNothingEarlierIsReopened(int $year, int $month): void
    {
        // One query, not one per reopening. The list of reopened months only
        // ever grows — every reopening there has ever been leaves a row — and
        // a check that walks it with a round trip each gets slower for ever.
        $unfinished = $this->table('accounting_periods as reopened')
            ->whereNotNull('reopened.reopened_at')
            ->whereRaw('(reopened.year * 12 + reopened.month) < ?', [$year * 12 + $month])
            ->whereNotExists(fn (Builder $query): Builder => $query
                ->from('accounting_periods as standing')
                ->whereColumn('standing.year', 'reopened.year')
                ->whereColumn('standing.month', 'reopened.month')
                ->whereNull('standing.reopened_at'))
            ->orderByDesc('reopened.year')
            ->orderByDesc('reopened.month')
            ->first(['reopened.year', 'reopened.month']);

        if ($unfinished !== null) {
            throw new InvalidArgumentException(sprintf(
                'Accounting month %04d-%02d is open after being reopened, and closing %04d-%02d '
                .'would make it final over an unfinished month. Close the earlier month first.',
                (int) $unfinished->year,
                (int) $unfinished->month,
                $year,
                $month,
            ));
        }
    }

    /**
     * Every moment of the month has a completed run behind it.
     *
     * Zero open items is not the same statement as "the books agree", and the
     * difference is the whole reason a run records the figures it compared. A
     * provider outage makes the daily job log the failure and move on — by
     * design, so one tenant's outage does not stop the rest — and without this
     * the month it silently skipped closes on nothing at all. The period table
     * has no UPDATE grant, so there is no reopening it afterwards.
     */
    private function assertCovered(int $year, int $month, Carbon $start, Carbon $end): void
    {
        $reached = $this->coveredUntil($start, $end);

        if ($reached < $end) {
            // Which kind of hole it is, because the answer decides what the
            // operator does: a failed run is re-run, a missing one waited for.
            $failed = $this->runs()
                ->where('state', 'failed')
                ->where('period_start', '<=', $reached)
                ->where('period_end', '>', $reached)
                ->value('failure_reason');

            throw MonthNotReconciled::uncovered(
                $year,
                $month,
                $reached,
                $failed === null ? null : (string) $failed,
            );
        }
    }

    /**
     * How far the completed runs reach from `$start` without a hole — `$end`
     * or later when the whole window is covered. ONE rule for the close and
     * for the report that says whether a close would be accepted: a second
     * copy of it is how the report would say "ready" for a month the close
     * then refuses.
     */
    private function coveredUntil(Carbon $start, Carbon $end): Carbon
    {
        $covered = $this->runs()
            ->where('state', 'completed')
            ->where('period_start', '<', $end)
            ->where('period_end', '>', $start)
            // A run cannot vouch for time that had not happened when it ran.
            // Nothing stops an operator asking for a window that reaches into
            // the future — the transaction ceiling's own message sends them to
            // `--from`/`--until`, and re-running the current month is the
            // obvious reaction — and such a run finishes cleanly over a period
            // half of which did not exist yet. Counted as coverage, the month
            // closes on days nobody compared, irreversibly.
            ->whereColumn('finished_at', '>=', 'period_end')
            ->orderBy('period_start')
            ->get();

        // Intervals, not day labels. Rounding each run down to the day it
        // starts on over-claims by up to a day: for a Europe/Budapest tenant
        // a run over UTC 04-01..05-01 begins at local 04-01 02:00, and read as
        // "covers local 04-01" it hides the two hours before it — the hours a
        // failed run over UTC 03-31 was supposed to look at. The close cannot
        // be undone, so the check is on time.
        $reached = $start->copy();

        foreach ($covered as $run) {
            // Explicit, though the comparison is on instants either way: the
            // two bugs this check has already had both lived in an offset
            // that travelled where nobody looked for it.
            $runStart = Carbon::parse((string) $run->period_start)->utc();
            $runEnd = Carbon::parse((string) $run->period_end)->utc();

            if ($runStart > $reached) {
                // A hole. Ordered by start, so nothing later can fill it.
                break;
            }

            if ($runEnd > $reached) {
                $reached = $runEnd;
            }

            if ($reached >= $end) {
                return $reached;
            }
        }

        return $reached;
    }

    /**
     * @param  list<BalanceTransaction>  $transactions
     * @param  list<SettledMovement>  $recorded
     * @return list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money, provider_reference: ?string}>
     */
    private function compare(array $transactions, array $recorded, Currency $currency): array
    {
        $ours = [];

        // Keyed on the kind as well as the reference. One reference can carry
        // two movements — a dispute takes money when it opens and returns it
        // when it is won, both against the same `dp_…` — and keyed on the
        // reference alone the second silently replaces the first.
        foreach ($recorded as $movement) {
            $ours[$this->movementKey($movement->type, $movement->gatewayReference)] = $movement;
        }

        $findings = [];
        $seen = [];

        foreach ($transactions as $transaction) {
            $comparable = $this->comparableAmount($transaction, $currency);

            if ($comparable === null) {
                // Settled in another balance and never presented in this one.
                // It belongs to a different currency's run; counted here it
                // would add minor units of one currency to another, which is
                // not a number.
                continue;
            }

            $reference = (string) $transaction->sourceReference;
            $key = $this->movementKey($transaction->type, $reference);
            $seen[$key] = true;
            $mine = $ours[$key] ?? null;

            if ($mine === null) {
                // Money moved and we did not notice. The whole amount is the
                // difference, because our side of it is nothing.
                $findings[] = [
                    'type' => ReconciliationItemType::MissingEvent,
                    'external' => $reference,
                    'internal' => null,
                    'difference' => $comparable,
                    'provider_reference' => $transaction->reference,
                ];

                continue;
            }

            if ($comparable->amountMinor === $mine->amount->amountMinor) {
                continue;
            }

            $findings[] = [
                // Kept apart from an amount mismatch when a rate is in play:
                // the customer was charged in one currency and the provider
                // settled in another, so the question is whether the rate
                // explains the difference — and only a person can say. Folded
                // together, every cross-border payment reads as a wrong
                // amount.
                'type' => $transaction->isForeign()
                    ? ReconciliationItemType::FxDifference
                    : ReconciliationItemType::AmountMismatch,
                'external' => $reference,
                'internal' => $reference,
                'difference' => $comparable->minus($mine->amount),
                'provider_reference' => $transaction->reference,
            ];
        }

        foreach ($recorded as $movement) {
            if (isset($seen[$this->movementKey($movement->type, $movement->gatewayReference)])) {
                continue;
            }

            // We recorded money that the provider has no record of moving.
            $findings[] = [
                'type' => ReconciliationItemType::UnknownTransaction,
                'external' => null,
                'internal' => $movement->gatewayReference,
                'difference' => Money::of(0, $currency)->minus($movement->amount),
                'provider_reference' => null,
            ];
        }

        return $findings;
    }

    private function movementKey(BalanceTransactionType $type, string $reference): string
    {
        return $type->value.'|'.$reference;
    }

    /**
     * The transaction's amount in the run's currency, or nothing.
     *
     * Our own rows hold what the customer was charged, so the presentment
     * amount is the figure to compare against — and it also decides which run
     * a movement belongs to. Exactly one, which is the point: matching on
     * either the presented or the settled currency put a cross-border payment
     * in two runs at once, where the presentment run found our record with no
     * movement behind it and the settlement run found a movement with no
     * record — one correct payment, two open items, both needing a person
     * before an irreversible close.
     */
    private function comparableAmount(BalanceTransaction $transaction, Currency $currency): ?Money
    {
        $presented = $transaction->presented ?? $transaction->gross;

        return $presented->currency->code === $currency->code ? $presented : null;
    }

    /**
     * @param  list<BalanceTransaction>  $transactions
     */
    private function totalOf(array $transactions, Currency $currency): Money
    {
        $total = Money::of(0, $currency);

        foreach ($transactions as $transaction) {
            $comparable = $this->comparableAmount($transaction, $currency);

            if ($comparable === null) {
                continue;
            }

            $total = $total->plus($comparable);
        }

        return $total;
    }

    /**
     * @param  list<SettledMovement>  $recorded
     */
    private function totalRecorded(array $recorded, Currency $currency): Money
    {
        $total = Money::of(0, $currency);

        foreach ($recorded as $movement) {
            $total = $total->plus($movement->amount);
        }

        return $total;
    }

    /**
     * What the ledger's PSP receivable says, or nothing.
     *
     * Null while the ledger is not the official source (HUMAN-QUEUE #1): the
     * mapping that writes 1100 arrives in M4.1, so until then the balance is
     * zero for a reason that has nothing to do with the provider. Compared
     * anyway it would make every transaction a difference, and a list where
     * everything is a difference is a list nobody reads.
     */
    private function ledgerTotal(Currency $currency): ?Money
    {
        if (! $this->ledger->isAuthoritative()) {
            return null;
        }

        return $this->ledger->balance('1100', $currency->code);
    }

    /**
     * A run that could not finish, written down as one.
     *
     * The row is the negative evidence: without it a window nobody could
     * reconcile is indistinguishable from one that came back clean, and the
     * close would grant the month on the strength of the second reading of the
     * first.
     */
    private function recordFailure(
        string $provider,
        Carbon $from,
        Carbon $until,
        Currency $currency,
        string $reason,
    ): void {
        $now = Date::now();

        $this->database->connection()->transaction(function () use (
            $provider, $from, $until, $currency, $reason, $now
        ): void {
            // A closed month's rows are final, and that includes the ones that
            // say a run failed. Written afterwards, a closed month would carry
            // a record of work done after it closed.
            $this->assertWindowOpen($from, $until);

            $existing = $this->runs()
                ->where('provider', $provider)
                ->where('period_start', $from)
                ->where('period_end', $until)
                ->where('currency', $currency->code)
                ->lockForUpdate()
                ->first();

            $row = [
                'state' => 'failed',
                'failure_reason' => Str::limit($reason, 480),
                'finished_at' => $now,
                'updated_at' => $now,
            ];

            if ($existing === null) {
                $this->runs()->insert($row + [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'provider' => $provider,
                    'period_start' => $from,
                    'period_end' => $until,
                    'currency' => $currency->code,
                    'started_at' => $now,
                    'created_at' => $now,
                ]);

                return;
            }

            if ((string) $existing->state === 'completed') {
                // This window has already been compared. A later outage
                // records itself, but must not take the comparison back:
                // coverage counts completed runs, so downgrading the state
                // would make an already-reconciled month unclosable until
                // somebody re-ran it — and the outage is the provider's, not
                // the books'.
                $this->runs()->where('id', $existing->id)->update([
                    'failure_reason' => Str::limit($reason, 480),
                    'updated_at' => $now,
                ]);

                return;
            }

            $this->runs()->where('id', $existing->id)->update($row);
        });
    }

    /**
     * @param  list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money, provider_reference: ?string}>  $findings
     */
    private function recordRun(
        string $provider,
        Carbon $from,
        Carbon $until,
        Currency $currency,
        Money $providerTotal,
        Money $recordedTotal,
        ?Money $ledgerTotal,
        array $findings,
    ): string {
        $now = Date::now();

        return $this->database->connection()->transaction(function () use (
            $provider, $from, $until, $currency, $providerTotal, $recordedTotal, $ledgerTotal, $findings, $now
        ): string {
            $existing = $this->runs()
                ->where('provider', $provider)
                ->where('period_start', $from)
                ->where('period_end', $until)
                ->where('currency', $currency->code)
                ->lockForUpdate()
                ->first();

            // Asked again inside the transaction. The first check runs before
            // the provider call, which takes as long as the provider takes —
            // long enough for a close to land in between, and the close cannot
            // be undone.
            $this->assertWindowOpen($from, $until);

            $runId = $existing === null ? (string) Str::uuid() : (string) $existing->id;

            $row = [
                'provider' => $provider,
                'period_start' => $from,
                'period_end' => $until,
                'state' => 'completed',
                'provider_total_minor' => $providerTotal->amountMinor,
                'recorded_total_minor' => $recordedTotal->amountMinor,
                'ledger_total_minor' => $ledgerTotal?->amountMinor,
                'currency' => $currency->code,
                'item_count' => count($findings),
                'finished_at' => $now,
                'updated_at' => $now,
            ];

            if ($existing === null) {
                $this->runs()->insert($row + [
                    'id' => $runId,
                    'tenant_id' => $this->tenants->id(),
                    'started_at' => $now,
                    'created_at' => $now,
                ]);
            } else {
                $this->runs()->where('id', $runId)->update($row);
            }

            $this->replaceFindings($runId, $findings, $now);

            $this->audit->record(
                action: 'reconciliation.run',
                resourceType: 'reconciliation_run',
                resourceId: $runId,
                actor: $this->actors->actor(),
                changes: [
                    'provider' => $provider,
                    'window' => $from->toIso8601String().'/'.$until->toIso8601String(),
                    'currency' => $currency->code,
                    'provider_total_minor' => $providerTotal->amountMinor,
                    'recorded_total_minor' => $recordedTotal->amountMinor,
                    'item_count' => count($findings),
                ],
            );

            return $runId;
        });
    }

    /**
     * @param  list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money, provider_reference: ?string}>  $findings
     */
    private function replaceFindings(string $runId, array $findings, Carbon $now): void
    {
        $existing = $this->items()->where('reconciliation_run_id', $runId)->get();

        $prints = [];

        foreach ($findings as $finding) {
            $print = $this->fingerprint(
                $finding['type']->value,
                $finding['external'],
                $finding['internal'],
                $finding['provider_reference'],
            );

            $prints[$print] = $finding;
        }

        $known = [];

        foreach ($existing as $row) {
            $print = $this->fingerprint(
                (string) $row->type,
                $row->external_reference === null ? null : (string) $row->external_reference,
                $row->internal_reference === null ? null : (string) $row->internal_reference,
                $row->provider_reference === null ? null : (string) $row->provider_reference,
            );

            $known[$print] = true;

            if (isset($prints[$print])) {
                $amount = $prints[$print]['difference']->amountMinor;
                $changed = (int) $row->amount_minor !== $amount;

                if ((string) $row->state === 'resolved' || ((string) $row->state === 'explained' && $changed)) {
                    // Reopened. A difference that comes back is a new question,
                    // and so is one that changed size: an explanation is given
                    // for a figure, and leaving it standing over a different
                    // figure lets one account of a one-forint rounding quietly
                    // cover half a million.
                    $this->items()->where('id', $row->id)->update([
                        'state' => 'open',
                        'amount_minor' => $amount,
                        'explanation' => null,
                        'explained_by' => null,
                        'explained_at' => null,
                        'updated_at' => $now,
                    ]);

                    continue;
                }

                if ($changed) {
                    $this->items()->where('id', $row->id)->update([
                        'amount_minor' => $amount,
                        'updated_at' => $now,
                    ]);
                }

                continue;
            }

            if ((string) $row->state !== 'open') {
                // An explanation stays. Without this the daily job would erase
                // every night what somebody wrote that day, and the month
                // would never close.
                continue;
            }

            // The difference is gone — usually because the event we were
            // missing finally arrived. Marked, not deleted: a findings table
            // the daily job can empty is a findings table that proves nothing.
            $this->items()->where('id', $row->id)->update([
                'state' => 'resolved',
                'updated_at' => $now,
            ]);
        }

        foreach ($prints as $print => $finding) {
            if (isset($known[$print])) {
                continue;
            }

            $this->items()->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'reconciliation_run_id' => $runId,
                'type' => $finding['type']->value,
                'external_reference' => $finding['external'],
                'internal_reference' => $finding['internal'],
                'provider_reference' => $finding['provider_reference'],
                'amount_minor' => $finding['difference']->amountMinor,
                'currency' => $finding['difference']->currency->code,
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        /** @var list<string> $openIds */
        $openIds = $this->items()
            ->where('reconciliation_run_id', $runId)
            ->where('state', 'open')
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if ($openIds !== []) {
            // Keyed on *which* items are open, not how many. By the count, a
            // day where one item was explained and a different one appeared
            // has the same key as the day before — so the new difference never
            // raises an alarm, and the one thing this job exists to say goes
            // unsaid.
            //
            // Somebody has to look. Until an outbox consumer exists this also
            // reaches the log, through the alarm list.
            $this->outbox->recordOnce(
                new OutboxEvent('reconciliation.items_open', [
                    'reconciliation_run_id' => $runId,
                    'item_count' => count($openIds),
                ]),
                'reconciliation.items_open:'.$runId.':'.substr(hash('sha256', implode(',', $openIds)), 0, 32),
            );
        }
    }

    /**
     * What makes one finding the same finding on the next run.
     *
     * The provider's own movement id is in it, and has to be: two movements
     * can share a source reference — a charge and one of its partial refunds,
     * or several partial refunds of one charge — and keyed on the source
     * alone they collapse into a single row carrying whichever difference was
     * written last. The others disappear without trace, which is the one
     * outcome this table exists to prevent.
     */
    private function fingerprint(string $type, ?string $external, ?string $internal, ?string $provider): string
    {
        return $type.'|'.($external ?? '').'|'.($internal ?? '').'|'.($provider ?? '');
    }

    /**
     * @return list<ReconciliationFinding>
     */
    private function findingsOf(string $runId): array
    {
        return $this->items()
            ->where('reconciliation_run_id', $runId)
            // Not the resolved ones: they are history, and a caller reading
            // `findings` is asking what this run holds against the books now.
            ->whereIn('state', ['open', 'explained'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): ReconciliationFinding => new ReconciliationFinding(
                id: (string) $row->id,
                type: ReconciliationItemType::from((string) $row->type),
                externalReference: $row->external_reference === null ? null : (string) $row->external_reference,
                internalReference: $row->internal_reference === null ? null : (string) $row->internal_reference,
                // Through the registry, not from a config lookup spelled out
                // here: the exponent is the currency's own fact, and a second
                // place that knows it is a second place that can be wrong.
                difference: Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
            ))
            ->all();
    }

    /**
     * A window that reaches into a month somebody has already closed.
     *
     * Refused, because the close is the statement that those figures are
     * final: a later run writing a fresh open item into a closed month leaves
     * a month that is both closed and unreconciled, and no way to say which.
     */
    private function assertWindowOpen(Carbon $from, Carbon $until): void
    {
        $day = $from->copy()->setTimezone($this->tenantRecords->timezone());
        $end = $until->copy()->setTimezone($this->tenantRecords->timezone());

        while ($day < $end) {
            if ($this->isClosed((int) $day->year, (int) $day->month)) {
                throw new InvalidArgumentException(sprintf(
                    'The window reaches into %04d-%02d, which is closed. A closed month\'s figures are final.',
                    $day->year,
                    $day->month,
                ));
            }

            $day = $day->addMonthNoOverflow()->startOfMonth();
        }
    }

    private function assertMonth(int $year, int $month): void
    {
        if ($month < 1 || $month > 12 || $year < 2000) {
            throw new InvalidArgumentException("There is no accounting month {$year}-{$month}.");
        }

        // A month that has not happened cannot be closed. Allowed, it would let
        // somebody freeze a year of empty books in advance, and the table has
        // no UPDATE grant to undo it with.
        [, $end] = $this->monthWindow($year, $month);

        if ($end->isFuture()) {
            throw new InvalidArgumentException(
                sprintf('%04d-%02d has not ended yet, and a month closes on figures that exist.', $year, $month)
            );
        }
    }

    /**
     * The month as the tenant lives it, not as UTC does.
     *
     * Every other boundary in this system is computed in the tenant's zone,
     * and a close computed in UTC disagrees with all of them: for a
     * Europe/Budapest tenant "March" would carry the first two hours of local
     * April and miss the first two of local March. A difference at 01:00 on
     * the first of April would then hold up the *March* close and never appear
     * in April's, which is the kind of thing nobody finds by reading the code.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function monthWindow(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1, 0, 0, 0, $this->tenantRecords->timezone());
        $end = $start->copy()->addMonth();

        // Computed in the tenant's calendar, handed back as instants. A Carbon
        // carrying an offset is bound into a query through the connection's
        // date format, which drops it — so a Budapest month start went to
        // PostgreSQL as an hour later than it is, and a run ending exactly on
        // the boundary fell out of the coverage query. The zone decides which
        // moments the month is; UTC is how they travel.
        return [$start->utc(), $end->utc()];
    }

    private function runs(): Builder
    {
        return $this->table('reconciliation_runs');
    }

    private function items(): Builder
    {
        return $this->table('reconciliation_items');
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

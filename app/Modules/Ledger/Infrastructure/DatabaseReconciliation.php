<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Reconciliation\MonthNotReconciled;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationFinding;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationItemType;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationResult;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransaction;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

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
final readonly class DatabaseReconciliation implements Reconciliation
{
    /** A page count no honest month reaches, and a runaway loop does. */
    private const MAX_PAGES = 1_000;

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private PaymentGateway $gateway,
        private SettledMovements $movements,
        private Ledger $ledger,
        private AuditLog $audit,
        private Outbox $outbox,
        private CurrentActor $actors,
        private Currencies $currencies,
    ) {}

    public function run(Carbon $from, Carbon $until, Currency $currency): ReconciliationResult
    {
        $provider = (string) Config::get('ventpay.payments.driver');
        $transactions = $this->fetchAll($from, $until);
        $recorded = $this->movements->between($from, $until, $currency);

        $findings = $this->compare($transactions, $recorded, $currency);

        $providerTotal = $this->totalOf($transactions, $currency);
        $recordedTotal = $this->totalRecorded($recorded, $currency);
        $ledgerTotal = $this->ledgerTotal($currency);

        $runId = $this->recordRun(
            $provider, $from, $until, $currency, $providerTotal, $recordedTotal, $ledgerTotal, $findings
        );

        return new ReconciliationResult(
            runId: $runId,
            providerTotal: $providerTotal,
            recordedTotal: $recordedTotal,
            ledgerTotal: $ledgerTotal,
            findings: $this->findingsOf($runId),
        );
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

        $now = Date::now();

        $this->database->connection()->transaction(function () use ($year, $month, $closedBy, $now): void {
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

    public function isClosed(int $year, int $month): bool
    {
        return $this->table('accounting_periods')
            ->where('year', $year)
            ->where('month', $month)
            ->exists();
    }

    /**
     * Every page of the provider's ledger for the window.
     *
     * @return list<BalanceTransaction>
     */
    private function fetchAll(Carbon $from, Carbon $until): array
    {
        $transactions = [];
        $cursor = null;
        $pages = 0;

        do {
            $page = $this->gateway->balanceTransactions($from, $until, $cursor);
            $transactions = [...$transactions, ...$page->transactions];
            $cursor = $page->nextCursor;

            if (++$pages > self::MAX_PAGES) {
                // A provider that never stops paging would otherwise hold this
                // process for ever, and a reconciliation that never finishes
                // is a month that never closes.
                throw new \RuntimeException(
                    'The provider returned more balance transaction pages than any real window has.'
                );
            }
        } while ($cursor !== null);

        return $transactions;
    }

    /**
     * @param  list<BalanceTransaction>  $transactions
     * @param  list<SettledMovement>  $recorded
     * @return list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money}>
     */
    private function compare(array $transactions, array $recorded, Currency $currency): array
    {
        $ours = [];

        foreach ($recorded as $movement) {
            $ours[$movement->gatewayReference] = $movement;
        }

        $findings = [];
        $seen = [];

        foreach ($transactions as $transaction) {
            if (! $transaction->type->expectsOurRecord()) {
                // A payout moves money from the provider's balance to our
                // bank; there is no payment of ours behind it, and looking for
                // one would report every payout as a missing event.
                continue;
            }

            $reference = $transaction->sourceReference;

            if ($reference === null) {
                $findings[] = [
                    'type' => ReconciliationItemType::MissingEvent,
                    'external' => $transaction->reference,
                    'internal' => null,
                    'difference' => $transaction->gross,
                ];

                continue;
            }

            $seen[$reference] = true;
            $mine = $ours[$reference] ?? null;

            if ($mine === null) {
                // Money moved and we did not notice. The whole amount is the
                // difference, because our side of it is nothing.
                $findings[] = [
                    'type' => ReconciliationItemType::MissingEvent,
                    'external' => $reference,
                    'internal' => null,
                    'difference' => $transaction->gross,
                ];

                continue;
            }

            if ($transaction->isForeign()) {
                // The customer was charged in one currency and the provider
                // settled in another. The numbers are *supposed* to differ, so
                // this is its own kind: the question is whether the difference
                // is the rate or a mistake, and only a person can say.
                $findings[] = [
                    'type' => ReconciliationItemType::FxDifference,
                    'external' => $reference,
                    'internal' => $reference,
                    'difference' => $transaction->gross->minus($mine->amount),
                ];

                continue;
            }

            // Gross against gross. The provider's fee is a separate movement
            // in its own books and an expense in ours; compared against the
            // net, every single transaction would differ by the commission and
            // the list would be noise.
            if ($transaction->gross->amountMinor !== $mine->amount->amountMinor) {
                $findings[] = [
                    'type' => ReconciliationItemType::AmountMismatch,
                    'external' => $reference,
                    'internal' => $reference,
                    'difference' => $transaction->gross->minus($mine->amount),
                ];
            }
        }

        foreach ($recorded as $movement) {
            if (isset($seen[$movement->gatewayReference])) {
                continue;
            }

            // We recorded money that the provider has no record of moving.
            $findings[] = [
                'type' => ReconciliationItemType::UnknownTransaction,
                'external' => null,
                'internal' => $movement->gatewayReference,
                'difference' => Money::of(0, $currency)->minus($movement->amount),
            ];
        }

        return $findings;
    }

    /**
     * @param  list<BalanceTransaction>  $transactions
     */
    private function totalOf(array $transactions, Currency $currency): Money
    {
        $total = Money::of(0, $currency);

        foreach ($transactions as $transaction) {
            if (! $transaction->type->expectsOurRecord()) {
                continue;
            }

            $total = $total->plus($transaction->gross);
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
     * @param  list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money}>  $findings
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

            return $runId;
        });
    }

    /**
     * @param  list<array{type: ReconciliationItemType, external: ?string, internal: ?string, difference: Money}>  $findings
     */
    private function replaceFindings(string $runId, array $findings, Carbon $now): void
    {
        $existing = $this->items()->where('reconciliation_run_id', $runId)->get();

        $prints = [];

        foreach ($findings as $finding) {
            $prints[$this->fingerprint($finding['type']->value, $finding['external'], $finding['internal'])] = $finding;
        }

        $known = [];

        foreach ($existing as $row) {
            $print = $this->fingerprint(
                (string) $row->type,
                $row->external_reference === null ? null : (string) $row->external_reference,
                $row->internal_reference === null ? null : (string) $row->internal_reference,
            );

            $known[$print] = true;

            if (isset($prints[$print])) {
                if ((string) $row->state === 'resolved') {
                    // It came back. A difference that reappears is a new
                    // question, not a settled one.
                    $this->items()->where('id', $row->id)->update([
                        'state' => 'open',
                        'amount_minor' => $prints[$print]['difference']->amountMinor,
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
                'amount_minor' => $finding['difference']->amountMinor,
                'currency' => $finding['difference']->currency->code,
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $open = $this->items()->where('reconciliation_run_id', $runId)->where('state', 'open')->count();

        if ($open > 0) {
            // Somebody has to look. Until an outbox consumer exists this also
            // reaches the log, through the alarm list.
            $this->outbox->recordOnce(
                new OutboxEvent('reconciliation.items_open', [
                    'reconciliation_run_id' => $runId,
                    'item_count' => $open,
                ]),
                'reconciliation.items_open:'.$runId.':'.$open,
            );
        }
    }

    private function fingerprint(string $type, ?string $external, ?string $internal): string
    {
        return $type.'|'.($external ?? '').'|'.($internal ?? '');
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

    private function assertMonth(int $year, int $month): void
    {
        if ($month < 1 || $month > 12 || $year < 2000 || $year > 2999) {
            throw new InvalidArgumentException("There is no accounting month {$year}-{$month}.");
        }
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function monthWindow(int $year, int $month): array
    {
        $start = Carbon::create($year, $month, 1, 0, 0, 0, 'UTC');

        return [$start, $start->copy()->addMonth()];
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

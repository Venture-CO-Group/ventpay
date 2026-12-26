<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Secrets;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\SealedColumn;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * ADR 0014 9.: moves every sealed secret of every registered column to the
 * active kid, tenant by tenant. Only the data key is re-wrapped
 * (SecretSealer::rewrap: the ciphertext and so the binding stay, and the result
 * has fully opened for its own row before it is written).
 *
 * One transaction per row, with an optimistic `WHERE <column> = <old value>`: a
 * row somebody saved meanwhile is skipped and the next run picks it up. A row
 * that does not open stays on its old kid and is counted and named. Resumable:
 * a run touches only rows that still need it.
 *
 * Runs on an owner-side connection (every tenant, both worlds), so in
 * production only in the one-off `ops` container — never in the scheduler,
 * whose containers do not hold the owner's password. Logs ids and kids only;
 * an applied run leaves one audit row per batch, tenant and world, written
 * as it goes (so an interrupted run has recorded what it moved), with counts
 * and kids, never a value.
 */
final class RewrapSealedSecrets
{
    public const BATCH = 500;

    /** At most this many failed row ids go into one audit row (the log has them all). */
    public const AUDITED_FAILED_IDS = 100;

    private const EMPTY = ['scanned' => 0, 'current' => 0, 'rewrapped' => 0, 'changed' => 0, 'failed' => 0];

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly SealedColumns $columns,
        private readonly WalksSealedColumns $walk,
        private readonly TenantContext $tenants,
        private readonly AuditLog $audit,
        private readonly int $batch = self::BATCH,
    ) {}

    /**
     * @param  (Closure(string, array<string, int>): void)|null  $progress  called after every batch with the column's running counts
     * @return array<string, array{scanned: int, current: int, rewrapped: int, changed: int, failed: int, failed_ids: list<string>}> by `table.column`
     *
     * @throws SealRefused when the sealer is not available
     */
    public function run(string $connection, bool $dryRun = false, ?Closure $progress = null): array
    {
        if (! $this->sealer->available()) {
            throw new SealRefused;
        }

        $toKid = (string) $this->sealer->activeKeyId();
        $result = [];

        foreach ($this->columns->all() as $column) {
            $tally = [...self::EMPTY, 'failed_ids' => []];

            $this->walk->eachTenant($connection, function (ConnectionInterface $owner, string $tenantId) use ($column, $dryRun, $progress, $toKid, &$tally): void {
                $after = '';
                /** @var array<string, array{mode: Mode, from: array<string, int>, rewrapped: int, changed: int, failed: list<string>}> $pending by world: moved, not yet audited */
                $pending = [];

                try {
                    do {
                        $rows = $this->walk->rows($owner, $column, $tenantId, $after, $this->batch);

                        foreach ($rows as $row) {
                            $after = (string) $row->id;
                            $tally['scanned']++;
                            [$outcome, $world, $from] = $this->row($owner, $column, $row, $dryRun);
                            $tally[$outcome]++;

                            if ($outcome === 'failed') {
                                $tally['failed_ids'][] = $after;
                            }

                            if ($outcome !== 'current') {
                                $pending[$world->value] ??= ['mode' => $world, 'from' => [], 'rewrapped' => 0, 'changed' => 0, 'failed' => []];
                                $pending[$world->value]['from'][$from] = ($pending[$world->value]['from'][$from] ?? 0) + 1;

                                if ($outcome === 'failed') {
                                    $pending[$world->value]['failed'][] = $after;
                                } else {
                                    $pending[$world->value][$outcome]++;
                                }
                            }
                        }

                        // After every batch, not at the end of the run: a run that dies later has still left its record.
                        if (! $dryRun) {
                            $this->flush($tenantId, $pending, $toKid);
                        }

                        if ($progress !== null && $rows->isNotEmpty()) {
                            $progress($column->name(), array_diff_key($tally, ['failed_ids' => true]));
                        }
                    } while ($rows->count() === $this->batch);
                } finally {
                    // An exception inside a batch: the rows of that batch already moved are audited all the same.
                    if (! $dryRun) {
                        $this->flush($tenantId, $pending, $toKid);
                    }
                }
            });

            $result[$column->name()] = $tally;
            Log::info('secrets.rewrap_column', ['event' => 'secrets.rewrap_column', 'column' => $column->name(), 'dry_run' => $dryRun, 'to_kid' => $toKid, ...array_diff_key($tally, ['failed_ids' => true])]);
        }

        return $result;
    }

    /** @return array{0: 'current'|'rewrapped'|'changed'|'failed', 1: Mode, 2: string} the outcome, the row's world, the kid it was on */
    private function row(ConnectionInterface $owner, SealedColumn $column, object $row, bool $dryRun): array
    {
        $old = (string) $row->{$column->column};
        $from = $this->sealer->keyIdOf($old) ?? KekStatus::INVALID;

        try {
            $binding = $column->bindingFor($row);
        } catch (Throwable) {
            Log::warning('secrets.rewrap_failed', ['event' => 'secrets.rewrap_failed', 'column' => $column->name(), 'row_id' => (string) $row->id, 'kid' => $from]);

            // A row the module cannot even bind is a row that does not open. Its world is still its own (the row's
            // `livemode`, when the table has one — every tenant table that holds a secret does): audited under that.
            $world = property_exists($row, 'livemode') && $row->livemode !== null ? Mode::fromLivemode((bool) $row->livemode) : Mode::Test;

            return ['failed', $world, $from];
        }

        if (! $this->sealer->needsRewrap($old)) {
            return ['current', $binding->world, $from];
        }

        try {
            $new = $this->sealer->rewrap($old, $binding);
        } catch (SealRefused) {
            Log::warning('secrets.rewrap_failed', ['event' => 'secrets.rewrap_failed', 'column' => $column->name(), 'row_id' => (string) $row->id, 'kid' => $from]);

            return ['failed', $binding->world, $from];
        }

        if ($dryRun) {
            return ['rewrapped', $binding->world, $from];
        }

        $update = [$column->column => $new];
        if ($column->kidColumn !== null) {
            $update[$column->kidColumn] = $this->sealer->keyIdOf($new);
        }

        $written = $owner->transaction(fn (): int => $owner->table($column->table)
            ->where('id', $row->id)
            ->where('tenant_id', $row->tenant_id)
            ->where($column->column, $old)
            ->update($update));

        return [$written === 1 ? 'rewrapped' : 'changed', $binding->world, $from];
    }

    /**
     * Audits and empties the pending entries. Emptied FIRST: if the audit of one world fails, the `finally` of the
     * caller finds nothing left to record a second time (a batch is never audited twice).
     *
     * @param  array<string, array{mode: Mode, from: array<string, int>, rewrapped: int, changed: int, failed: list<string>}>  $pending
     */
    private function flush(string $tenantId, array &$pending, string $toKid): void
    {
        $entries = $pending;
        $pending = [];

        $this->audit($tenantId, $entries, $toKid);
    }

    /**
     * One audit row per world of the tenant for what a batch moved: the kids rows moved from, the kid they moved to, the
     * counts — and the ids of the rows that failed. Never a sealed text, never a value.
     *
     * @param  array<string, array{mode: Mode, from: array<string, int>, rewrapped: int, changed: int, failed: list<string>}>  $pending
     */
    private function audit(string $tenantId, array $pending, string $toKid): void
    {
        foreach ($pending as $entry) {
            $this->tenants->runFor($tenantId, fn () => $this->audit->record(
                action: 'connector_secret.rewrapped',
                resourceType: 'connector_secret',
                resourceId: null,
                actor: AuditActor::system(),
                changes: [
                    'to_kid' => $toKid,
                    'from_kids' => $entry['from'],
                    'rewrapped' => $entry['rewrapped'],
                    'changed' => $entry['changed'],
                    'failed' => count($entry['failed']),
                    'failed_ids' => array_slice($entry['failed'], 0, self::AUDITED_FAILED_IDS),
                ],
            ), $entry['mode']);
        }
    }
}

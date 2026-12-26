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
 * an applied run leaves one audit row per tenant and world, with counts and
 * kids, never a value.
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
        /** @var array<string, array{tenant: string, mode: Mode, from: array<string, int>, rewrapped: int, changed: int, failed: list<string>}> $audited */
        $audited = [];

        foreach ($this->columns->all() as $column) {
            $tally = [...self::EMPTY, 'failed_ids' => []];

            $this->walk->eachTenant($connection, function (ConnectionInterface $owner, string $tenantId) use ($column, $dryRun, $progress, &$tally, &$audited): void {
                $after = '';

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
                            $key = $tenantId.'|'.$world->value;
                            $audited[$key] ??= ['tenant' => $tenantId, 'mode' => $world, 'from' => [], 'rewrapped' => 0, 'changed' => 0, 'failed' => []];
                            $audited[$key]['from'][$from] = ($audited[$key]['from'][$from] ?? 0) + 1;

                            if ($outcome === 'failed') {
                                $audited[$key]['failed'][] = $after;
                            } else {
                                $audited[$key][$outcome]++;
                            }
                        }
                    }

                    if ($progress !== null && $rows->isNotEmpty()) {
                        $progress($column->name(), array_diff_key($tally, ['failed_ids' => true]));
                    }
                } while ($rows->count() === $this->batch);
            });

            $result[$column->name()] = $tally;
            Log::info('secrets.rewrap_column', ['event' => 'secrets.rewrap_column', 'column' => $column->name(), 'dry_run' => $dryRun, 'to_kid' => $toKid, ...array_diff_key($tally, ['failed_ids' => true])]);
        }

        if (! $dryRun) {
            $this->audit($audited, $toKid);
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

            // A row the module cannot even bind is a row that does not open; it has no world to audit under, so the test one.
            return ['failed', Mode::Test, $from];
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
     * One audit row per tenant and world: the kids rows moved from, the kid they moved to, the counts —
     * and the ids of the rows that failed. Never a sealed text, never a value.
     *
     * @param  array<string, array{tenant: string, mode: Mode, from: array<string, int>, rewrapped: int, changed: int, failed: list<string>}>  $audited
     */
    private function audit(array $audited, string $toKid): void
    {
        foreach ($audited as $entry) {
            $this->tenants->runFor($entry['tenant'], fn () => $this->audit->record(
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

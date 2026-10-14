<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * Empties `integration_setups.abandon_reason` past
 * `ventpay.retention.integration_abandon_reason_days` (owner decision,
 * 2026-10-01).
 *
 * UNLIKE ITS SIBLINGS, this runs on the APPLICATION connection, not the
 * owner's: `integration_setups` grants the application role `update`
 * (`TenantPolicy::apply(…, ['select', 'insert', 'update'])`), because the
 * wizard's own writes need it — and an UPDATE that only ever sets one column
 * to `null` needs nothing more than that same grant. `ventpay:compact-tokens`
 * and `ventpay:prune-mail-dispatches` need the owner connection because they
 * DELETE, which the application role is deliberately never granted on an
 * append-only or append-mostly table.
 *
 * Being on that same connection is also why this is the one maintenance
 * command that binds each tenant through `TenantContext::runFor()` rather
 * than a raw `set_config` of its own: `PostgresTenantContext` mirrors onto
 * the DEFAULT connection, the very one this command runs on, so `runFor()`
 * both scopes every statement inside it to the right tenant AND restores
 * whatever was bound before once it returns — the owner-connection prunes
 * reset their own `set_config` by hand because `TenantContext` has no
 * opinion about a connection it never touches.
 *
 * Nothing else about the row changes: the setup stays `abandoned`,
 * `abandoned_at` stays, and the CHECK constraint on `integration_setups`
 * only ties `abandoned_at` to the state — a pruned row is still validly
 * `abandoned`.
 */
final class VentpayPruneIntegrationAbandonReasonsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-integration-abandon-reasons
        {--dry-run : Report what would be emptied and change nothing}';

    /** @var string */
    protected $description = 'Empty integration_setups.abandon_reason past its retention window, keeping the row.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
        private readonly TenantContext $tenants,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        $days = (int) Config::get('ventpay.retention.integration_abandon_reason_days');

        if ($days <= 0) {
            // A non-positive window is not "prune aggressively", it is a
            // misconfiguration (packet 2 review round 2): `subDays(0)` or a
            // negative value puts the cutoff at or after now, which would
            // empty the reason of a setup abandoned moments ago — the one
            // case the retention window exists to NOT do.
            $this->error("ventpay.retention.integration_abandon_reason_days is {$days}; refusing to prune with a non-positive retention window.");

            return self::FAILURE;
        }

        $cutoff = Date::now()->subDays($days);
        $connectionName = (string) Config::get('database.default');
        $connection = $database->connection($connectionName);
        $dryRun = (bool) $this->option('dry-run');

        $total = 0;

        foreach ($connection->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
            $tenantId = (string) $tenantId;

            // integration_setups belongs to neither world (ADR 0004); test is
            // the one that always exists.
            $total += $this->tenants->runFor($tenantId, function () use ($connection, $connectionName, $tenantId, $cutoff, $dryRun): int {
                $query = $connection->table('integration_setups')
                    ->where('state', 'abandoned')
                    ->where('abandoned_at', '<', $cutoff)
                    ->whereNotNull('abandon_reason');

                if ($dryRun) {
                    return $query->count();
                }

                return $connection->transaction(function () use ($connection, $connectionName, $tenantId, $cutoff): int {
                    $ids = $connection->table('integration_setups')
                        ->where('state', 'abandoned')
                        ->where('abandoned_at', '<', $cutoff)
                        ->whereNotNull('abandon_reason')
                        ->pluck('id')
                        ->all();

                    if ($ids === []) {
                        return 0;
                    }

                    $affected = $connection->table('integration_setups')
                        ->whereIn('id', $ids)
                        ->update(['abandon_reason' => null]);

                    $this->maintenance->record(
                        connection: $connectionName,
                        command: 'ventpay:prune-integration-abandon-reasons',
                        target: 'integration_setups',
                        affected: $affected,
                        actor: $this->actors->actor(),
                        options: ['tenant_id' => $tenantId],
                        cutoff: $cutoff,
                    );

                    return $affected;
                });
            }, Mode::Test);
        }

        $verb = $dryRun ? 'would be emptied' : 'emptied';
        $this->components->info("{$total} integration setup abandon reason(s) older than {$days} days {$verb}.");

        return self::SUCCESS;
    }
}

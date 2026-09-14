<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * Ends the raw inbound events, which `ventpay.retention.gateway_events_months`
 * has always said end at twenty-four months and nothing has ever enforced.
 *
 * A retention rule in a config file with nothing acting on it is "we keep it
 * for ever" wearing a better hat. It matters more here than elsewhere: these
 * rows hold a provider's verbatim message about a named customer's payment,
 * they are append-only by grant, they carry no tenant, and so nothing else in
 * the system — not a tenant offboarding, not an erasure request — can ever
 * reach them.
 *
 * On the owner connection, deliberately. Giving the application role DELETE
 * here to enable a prune would also give it DELETE on the request path, and an
 * append-only table the request path can empty is not append-only. The
 * removal-guard trigger lets the owner through for exactly this.
 *
 * Every batch writes its own `maintenance_runs` row, in the same transaction as
 * the deletion it describes — see that migration for why the audit log is not
 * where this belongs.
 *
 * Only processed work is removed. A pending or dead-lettered event older than
 * the window is a question nobody answered, and deleting it would destroy the
 * evidence rather than the record.
 */
final class VentpayPruneGatewayEventsCommand extends Command
{
    /** How many events one transaction removes. */
    private const BATCH = 500;

    /** @var string */
    protected $signature = 'ventpay:prune-gateway-events
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete gateway events past their retention window.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        $months = (int) Config::get('ventpay.retention.gateway_events_months');
        $cutoff = Date::now()->subMonths($months);

        $ids = $connection->table('gateway_events')
            ->join('gateway_event_processing', 'gateway_event_processing.gateway_event_id', '=', 'gateway_events.id')
            ->where('gateway_events.received_at', '<', $cutoff)
            // Never a pending or failed one, however old: that is an open
            // question, and the raw body is what answering it starts from.
            ->whereIn('gateway_event_processing.state', ['processed', 'ignored'])
            ->pluck('gateway_events.id')
            ->all();

        if ($ids === []) {
            $this->info("No gateway event is older than {$months} months and finished with.");

            return self::SUCCESS;
        }

        if ((bool) $this->option('dry-run')) {
            $this->info(count($ids).' gateway event(s) would be deleted.');

            return self::SUCCESS;
        }

        // In batches. A long backlog through one IN-list is one transaction
        // holding locks on an append-only table for as long as it takes, and
        // the work is resumable either way — the next run picks up whatever
        // this one did not reach.
        //
        // Not covered by a test, and deliberately so: on any fixture small
        // enough to write, one batch and many behave identically, and a test
        // that asserted the batch count would be asserting this line back to
        // itself rather than anything the command does.
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $connection->transaction(function () use ($connection, $connectionName, $batch, $months, $cutoff): void {
                // Children first: the work state points at the event, and the
                // foreign key is what keeps a half-deleted pair from existing.
                $connection->table('gateway_event_processing')->whereIn('gateway_event_id', $batch)->delete();
                $connection->table('gateway_events')->whereIn('id', $batch)->delete();

                // In the same transaction as the deletion, and per batch. A
                // run that dies half way then still accounts for what it had
                // already removed — written at the end instead, a crash means
                // the rows are gone and nothing says so.
                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:prune-gateway-events',
                    target: 'gateway_events',
                    affected: count($batch),
                    actor: $this->actors->actor(),
                    options: ['connection' => $connectionName, 'retention_months' => $months],
                    cutoff: $cutoff,
                );
            });
        }

        $this->info(count($ids).' gateway event(s) deleted.');

        return self::SUCCESS;
    }
}

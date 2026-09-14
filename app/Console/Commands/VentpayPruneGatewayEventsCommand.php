<?php

declare(strict_types=1);

namespace App\Console\Commands;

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
 * Only processed work is removed. A pending or dead-lettered event older than
 * the window is a question nobody answered, and deleting it would destroy the
 * evidence rather than the record.
 */
final class VentpayPruneGatewayEventsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-gateway-events
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete gateway events past their retention window.';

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

        $connection->transaction(function () use ($connection, $ids): void {
            // Children first: the work state points at the event, and the
            // foreign key is what keeps a half-deleted pair from existing.
            $connection->table('gateway_event_processing')->whereIn('gateway_event_id', $ids)->delete();
            $connection->table('gateway_events')->whereIn('id', $ids)->delete();
        });

        $this->info(count($ids).' gateway event(s) deleted.');

        return self::SUCCESS;
    }
}

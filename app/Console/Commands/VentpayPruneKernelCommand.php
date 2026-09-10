<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;

/**
 * Deletes the kernel's expired working data.
 *
 * idempotency_keys hold a stored response body, and outbox_events hold a
 * payload: both will contain customer data, so both need a retention period
 * and a way to end it. Without one, "we keep it forever" is the policy by
 * default, which is not a policy anyone chose.
 *
 * It runs on the owner connection deliberately. Giving the application role
 * DELETE on these tables to enable a prune would also give it DELETE on the
 * request path, and an audit-adjacent record that the request path can remove
 * is not a record.
 */
final class VentpayPruneKernelCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-kernel
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete expired idempotency keys and delivered outbox events';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        $dryRun = (bool) $this->option('dry-run');

        $keysBefore = Date::now()->subHours((int) Config::get('ventpay.retention.idempotency_grace_hours'));
        $eventsBefore = Date::now()->subDays((int) Config::get('ventpay.retention.outbox_days'));

        $keys = $connection->table('idempotency_keys')->where('expires_at', '<', $keysBefore);
        // Delivered events only: an unpublished or dead-lettered event is
        // unfinished business, and pruning it would lose it.
        $events = $connection->table('outbox_events')
            ->whereNotNull('published_at')
            ->where('published_at', '<', $eventsBefore);

        if ($dryRun) {
            $this->components->info(
                $keys->count().' idempotency key(s) and '.$events->count()
                .' delivered outbox event(s) would be deleted.'
            );

            return self::SUCCESS;
        }

        $deletedKeys = $keys->delete();
        $deletedEvents = $events->delete();

        $this->components->info(
            "Deleted {$deletedKeys} idempotency key(s) and {$deletedEvents} delivered outbox event(s)."
        );

        return self::SUCCESS;
    }
}

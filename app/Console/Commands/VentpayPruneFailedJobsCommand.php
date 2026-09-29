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
 * Ends `failed_jobs` rows past `ventpay.retention.failed_jobs_days`
 * (HUMAN-QUEUE #81 a, PR #91 review S4).
 *
 * Laravel's own `queue:prune-failed` was scheduled for this and, on this
 * database, cannot do it: the application role has no DELETE on
 * `failed_jobs` — and, until the grant this ships beside adds SELECT and
 * INSERT, could not even record a failure in the first place. Neither gap
 * is one to close by granting DELETE to the application role: a table a
 * request-path connection can empty is not a retention record, it is a
 * variable. Owner connection, same as `ventpay:prune-gateway-events` and
 * `ventpay:prune-kernel`, and for the same reason.
 *
 * `SafeFailedJobProvider`/`SafeHorizonJobRepository` are what keep the
 * `exception` column itself safe (HUMAN-QUEUE #81 a); this is only how long
 * a safe row is kept.
 */
final class VentpayPruneFailedJobsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-failed-jobs
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete failed_jobs rows past their retention window';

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

        $days = (int) Config::get('ventpay.retention.failed_jobs_days');
        $cutoff = Date::now()->subDays($days);

        $query = $connection->table('failed_jobs')->where('failed_at', '<', $cutoff);

        if ((bool) $this->option('dry-run')) {
            $this->components->info($query->count()." failed job(s) older than {$days} days would be deleted.");

            return self::SUCCESS;
        }

        $affected = 0;

        $connection->transaction(function () use ($connectionName, $query, $days, $cutoff, &$affected): void {
            $affected = $query->delete();

            $this->maintenance->record(
                connection: $connectionName,
                command: 'ventpay:prune-failed-jobs',
                target: 'failed_jobs',
                affected: $affected,
                actor: $this->actors->actor(),
                options: ['connection' => $connectionName, 'retention_days' => $days],
                cutoff: $cutoff,
            );
        });

        $this->components->info("Deleted {$affected} failed job(s) older than {$days} days.");

        return self::SUCCESS;
    }
}

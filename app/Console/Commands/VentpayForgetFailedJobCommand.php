<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;

/**
 * Forgets one failed job's row — `queue:forget`'s job, on the owner
 * connection (HUMAN-QUEUE #81 a, PR #91 review S2).
 *
 * `queue:forget` calls `queue.failer->forget($id)`, which runs on the
 * DEFAULT (app-role) connection and has no DELETE on `failed_jobs` — see
 * `ventpay:retry-failed-jobs`'s own docblock for the full reason. `queue:
 * forget` must not be run against this database; this command replaces it.
 */
final class VentpayForgetFailedJobCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:forget-failed-job
        {id : The uuid of the failed job}
        {--connection=pgsql_owner : The owner connection the delete runs on}';

    /** @var string */
    protected $description = 'Forget one failed job row, on the owner connection';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        /** @var string $id */
        $id = $this->argument('id');

        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        $affected = 0;

        $connection->transaction(function () use ($connection, $connectionName, $id, &$affected): void {
            $affected = $connection->table('failed_jobs')->where('uuid', $id)->delete();

            if ($affected > 0) {
                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:forget-failed-job',
                    target: 'failed_jobs',
                    affected: $affected,
                    actor: $this->actors->actor(),
                    options: ['uuid' => $id],
                );
            }
        });

        if ($affected === 0) {
            $this->components->error("No failed job matches the ID [{$id}].");

            return self::FAILURE;
        }

        $this->components->info("Failed job [{$id}] forgotten.");

        return self::SUCCESS;
    }
}

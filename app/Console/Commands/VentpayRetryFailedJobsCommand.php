<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Queue\Events\JobRetryRequested;
use Illuminate\Support\Facades\Event;

/**
 * Pushes a failed job back onto its queue, and forgets its row — the same
 * two steps `queue:retry` takes (HUMAN-QUEUE #81 a, PR #91 review S2).
 *
 * `queue:retry` cannot finish on this database: after a successful push it
 * calls `queue.failer->forget($id)`, which is `SafeFailedJobProvider`
 * wrapping the STOCK `database-uuids` provider on the DEFAULT (app-role)
 * connection — and the application role has no DELETE on `failed_jobs`
 * (`ventpay:prune-failed-jobs`'s own docblock says why: a table a
 * request-path connection can empty is not a retention record). The push
 * itself succeeds; the DELETE throws, Laravel's own command has no
 * transaction around the two steps, so the job is retried AND the row
 * stays — the next `queue:retry all` retries it again, forever.
 * `queue:forget` and `queue:flush` fail the exact same way, on the exact
 * same missing grant.
 *
 * `queue:retry`, `queue:forget` and `queue:flush` must not be run against
 * this database. This command (and `ventpay:forget-failed-job`) replace the
 * two that mutate: read-only lookups (`find`, `ids`) still go through the
 * ordinary `queue.failer` — SELECT is granted — and only the forget-delete
 * at the end moves to the owner connection, same as
 * `ventpay:prune-failed-jobs`.
 *
 * `--range` is not reproduced from `queue:retry`: it addresses the plain
 * `database` failed-job driver's integer primary key, and
 * `QUEUE_FAILED_DRIVER` here is `database-uuids` — every id `queue.failer`
 * hands back is already a uuid, which `--queue` and an explicit id list
 * already cover.
 */
final class VentpayRetryFailedJobsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:retry-failed-jobs
        {id?* : The uuid of a failed job, or "all" to retry every one}
        {--queue= : Retry every failed job on this queue}
        {--connection=pgsql_owner : The owner connection the forget-delete runs on}';

    /** @var string */
    protected $description = 'Push a failed job back onto its queue, and forget its row on the owner connection';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(QueueFactory $queue, DatabaseManager $database): int
    {
        $failer = $this->laravel['queue.failer'];
        $ids = $this->jobIds($failer);

        if ($ids === []) {
            $this->components->info('No retryable jobs found.');

            return self::SUCCESS;
        }

        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $connection = $database->connection($connectionName);

        $this->components->info('Pushing failed queue jobs back onto the queue.');

        foreach ($ids as $id) {
            $job = $failer->find($id);

            if ($job === null) {
                $this->components->error("Unable to find failed job with ID [{$id}].");

                continue;
            }

            Event::dispatch(new JobRetryRequested($job));

            $this->components->task((string) $id, function () use ($queue, $job, $connection, $connectionName, $id): void {
                $queue->connection($job->connection)->pushRaw(
                    $this->resetAttempts($job->payload),
                    $job->queue,
                );

                // The delete and its maintenance record in one transaction,
                // on the OWNER connection. The push above is NOT part of it
                // — a queue is not a database — so the order is Laravel's
                // own: push, then delete. A delete that fails after a
                // successful push leaves the row, and a later retry pushes
                // the job again. Tolerable because every queued job takes
                // ids and is idempotent or unique (QueuedJobConstructors-
                // AreScalarTest); it fails loudly rather than silently.
                $connection->transaction(function () use ($connection, $connectionName, $job, $id): void {
                    $deleted = $connection->table('failed_jobs')->where('uuid', $id)->delete();

                    $this->maintenance->record(
                        connection: $connectionName,
                        command: 'ventpay:retry-failed-jobs',
                        target: 'failed_jobs',
                        affected: $deleted,
                        actor: $this->actors->actor(),
                        options: ['uuid' => (string) $id, 'queue' => $job->queue],
                    );
                });
            });
        }

        $this->newLine();

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function jobIds(mixed $failer): array
    {
        /** @var list<string> $ids */
        $ids = (array) $this->argument('id');

        if (count($ids) === 1 && $ids[0] === 'all') {
            return $failer->ids($this->option('queue'));
        }

        if ($queue = $this->option('queue')) {
            return $failer->ids($queue);
        }

        return array_values(array_unique(array_filter($ids, fn (string $id): bool => $id !== '')));
    }

    /**
     * Applicable to Redis and other jobs which store attempts in their
     * payload — the same reset `queue:retry` itself does.
     */
    private function resetAttempts(string $payload): string
    {
        $decoded = json_decode($payload, true);

        if (is_array($decoded) && isset($decoded['attempts'])) {
            $decoded['attempts'] = 0;
        }

        return (string) json_encode($decoded);
    }
}

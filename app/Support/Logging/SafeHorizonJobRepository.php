<?php

declare(strict_types=1);

namespace App\Support\Logging;

use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;
use Throwable;

/**
 * Horizon's `JobRepository`, decorated the same way `SafeFailedJobProvider`
 * decorates `queue.failer` (HUMAN-QUEUE #81 a).
 *
 * `RedisJobRepository::failed()` writes `'exception' => (string) $exception`
 * straight into the Redis hash the dashboard reads — a `QueryException`'s
 * bound value reaches there exactly as it would reach `failed_jobs`, on a key
 * with a TTL (`horizon.trim.failed`) standing in for the retention a DELETE
 * grant enforces on the SQL table.
 */
final class SafeHorizonJobRepository implements JobRepository
{
    public function __construct(private readonly JobRepository $inner) {}

    public function nextJobId()
    {
        return $this->inner->nextJobId();
    }

    public function totalRecent()
    {
        return $this->inner->totalRecent();
    }

    public function totalFailed()
    {
        return $this->inner->totalFailed();
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getRecent($afterIndex = null)
    {
        return $this->inner->getRecent($afterIndex);
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getFailed($afterIndex = null)
    {
        return $this->inner->getFailed($afterIndex);
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getPending($afterIndex = null)
    {
        return $this->inner->getPending($afterIndex);
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getCompleted($afterIndex = null)
    {
        return $this->inner->getCompleted($afterIndex);
    }

    /**
     * @return Collection<array-key, mixed>
     */
    public function getSilenced($afterIndex = null)
    {
        return $this->inner->getSilenced($afterIndex);
    }

    public function countRecent()
    {
        return $this->inner->countRecent();
    }

    public function countFailed()
    {
        return $this->inner->countFailed();
    }

    public function countPending()
    {
        return $this->inner->countPending();
    }

    public function countCompleted()
    {
        return $this->inner->countCompleted();
    }

    public function countSilenced()
    {
        return $this->inner->countSilenced();
    }

    public function countRecentlyFailed()
    {
        return $this->inner->countRecentlyFailed();
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return Collection<array-key, mixed>
     */
    public function getJobs(array $ids, $indexFrom = 0)
    {
        return $this->inner->getJobs($ids, $indexFrom);
    }

    public function pushed($connection, $queue, JobPayload $payload)
    {
        $this->inner->pushed($connection, $queue, $payload);
    }

    public function reserved($connection, $queue, JobPayload $payload)
    {
        $this->inner->reserved($connection, $queue, $payload);
    }

    public function released($connection, $queue, JobPayload $payload, $delay = 0)
    {
        $this->inner->released($connection, $queue, $payload, $delay);
    }

    public function remember($connection, $queue, JobPayload $payload)
    {
        $this->inner->remember($connection, $queue, $payload);
    }

    /**
     * @param  Collection<array-key, mixed>  $payloads
     */
    public function migrated($connection, $queue, Collection $payloads)
    {
        $this->inner->migrated($connection, $queue, $payloads);
    }

    public function completed(JobPayload $payload, $failed = false, $silenced = false)
    {
        $this->inner->completed($payload, $failed, $silenced);
    }

    /**
     * @param  array<array-key, mixed>  $ids
     */
    public function deleteMonitored(array $ids)
    {
        $this->inner->deleteMonitored($ids);
    }

    public function trimRecentJobs()
    {
        $this->inner->trimRecentJobs();
    }

    public function trimFailedJobs()
    {
        $this->inner->trimFailedJobs();
    }

    public function trimMonitoredJobs()
    {
        $this->inner->trimMonitoredJobs();
    }

    public function findFailed($id)
    {
        return $this->inner->findFailed($id);
    }

    public function failed($exception, $connection, $queue, JobPayload $payload)
    {
        $this->inner->failed(self::sanitize($exception), $connection, $queue, $payload);
    }

    public function storeRetryReference($id, $retryId)
    {
        $this->inner->storeRetryReference($id, $retryId);
    }

    public function deleteFailed($id)
    {
        return $this->inner->deleteFailed($id);
    }

    /**
     * `JobRepository::failed()` declares `\Exception` (narrower than
     * `\Throwable`, per its own phpDoc) and does `(string) $exception` on
     * whatever arrives — {@see SanitizedFailureText} satisfies the
     * declared type and its `__toString()` is exactly the reduced text,
     * the same wrapper `SafeFailedJobProvider` uses for `queue.failer`.
     */
    private static function sanitize(mixed $exception): SanitizedFailureText
    {
        if (! $exception instanceof Throwable) {
            return new SanitizedFailureText((string) $exception);
        }

        if (SafeReason::databaseCause($exception) === null) {
            return new SanitizedFailureText(EscapeLineBreaks::escape((string) $exception));
        }

        return new SanitizedFailureText(SafeReason::of($exception));
    }
}

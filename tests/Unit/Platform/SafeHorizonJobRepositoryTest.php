<?php

declare(strict_types=1);

use App\Support\Logging\SafeHorizonJobRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\JobPayload;

/**
 * HUMAN-QUEUE #81 (a), the Horizon half: `RedisJobRepository::failed()`
 * stores `'exception' => (string) $exception` straight into Redis — the
 * same full message-and-trace shape as `failed_jobs`, on the dashboard's own
 * backing store this time, with a TTL instead of a DELETE grant standing in
 * for retention.
 */
final class FakeJobRepository implements JobRepository
{
    public mixed $storedException = null;

    public function nextJobId() {}

    public function totalRecent()
    {
        return 0;
    }

    public function totalFailed()
    {
        return 0;
    }

    public function getRecent($afterIndex = null)
    {
        return new Collection;
    }

    public function getFailed($afterIndex = null)
    {
        return new Collection;
    }

    public function getPending($afterIndex = null)
    {
        return new Collection;
    }

    public function getCompleted($afterIndex = null)
    {
        return new Collection;
    }

    public function getSilenced($afterIndex = null)
    {
        return new Collection;
    }

    public function countRecent()
    {
        return 0;
    }

    public function countFailed()
    {
        return 0;
    }

    public function countPending()
    {
        return 0;
    }

    public function countCompleted()
    {
        return 0;
    }

    public function countSilenced()
    {
        return 0;
    }

    public function countRecentlyFailed()
    {
        return 0;
    }

    public function getJobs(array $ids, $indexFrom = 0)
    {
        return new Collection;
    }

    public function pushed($connection, $queue, JobPayload $payload) {}

    public function reserved($connection, $queue, JobPayload $payload) {}

    public function released($connection, $queue, JobPayload $payload, $delay = 0) {}

    public function remember($connection, $queue, JobPayload $payload) {}

    public function migrated($connection, $queue, Collection $payloads) {}

    public function completed(JobPayload $payload, $failed = false, $silenced = false) {}

    public function deleteMonitored(array $ids) {}

    public function trimRecentJobs() {}

    public function trimFailedJobs() {}

    public function trimMonitoredJobs() {}

    public function findFailed($id) {}

    public function failed($exception, $connection, $queue, JobPayload $payload)
    {
        $this->storedException = $exception;
    }

    public function storeRetryReference($id, $retryId) {}

    public function deleteFailed($id)
    {
        return 1;
    }
}

function fake_job_payload(): JobPayload
{
    return new JobPayload((string) json_encode(['uuid' => 'job-1', 'displayName' => 'Fake']));
}

it('egy e-mail kötésű QueryException nem hagy e-mailt a Horizon Redis tárolójába küldött szövegben', function () {
    $inner = new FakeJobRepository;
    $repository = new SafeHorizonJobRepository($inner);

    $previous = new PDOException('SQLSTATE[23505]: Key (email)=(anna@example.test) already exists.');
    $exception = new QueryException('pgsql', 'insert into customers (email) values (?)', ['anna@example.test'], $previous);

    $repository->failed($exception, 'redis', 'default', fake_job_payload());

    $stored = (string) $inner->storedException;

    expect($stored)->not->toContain('anna@example.test')
        ->and($stored)->toContain('SQLSTATE');
});

it('nem adatbázis-kivételnél a teljes szöveg megmarad, csak a sortörés kerül escape-elésre', function () {
    $inner = new FakeJobRepository;
    $repository = new SafeHorizonJobRepository($inner);

    $exception = new RuntimeException("business rule violated\nsecond forged line");

    $repository->failed($exception, 'redis', 'default', fake_job_payload());

    $stored = (string) $inner->storedException;

    expect($stored)->toContain('business rule violated')
        ->and($stored)->not->toContain("\nsecond forged line")
        ->and($stored)->toContain('\\nsecond forged line');
});

it('nem adatbázis-kivételnél az URL-hitelesítőt és a Luhn-érvényes PAN-t is kitakarja a Redisbe küldött szövegből (PR #91 review S3)', function () {
    $inner = new FakeJobRepository;
    $repository = new SafeHorizonJobRepository($inner);

    $pan = str_repeat('4242', 4);
    $exception = new RuntimeException(
        "cURL error for https://hooks.example.test/in?token=abc123 timed out, card {$pan} declined"
    );

    $repository->failed($exception, 'redis', 'default', fake_job_payload());

    $stored = (string) $inner->storedException;

    expect($stored)->not->toContain('token=abc123')
        ->and($stored)->toContain('[query removed]')
        ->and($stored)->not->toContain($pan)
        ->and($stored)->toContain('[redacted]');
});

it('minden más hívást változatlanul a becsomagolt repository-nak ad át', function () {
    $inner = new FakeJobRepository;
    $repository = new SafeHorizonJobRepository($inner);

    expect($repository->totalRecent())->toBe(0)
        ->and($repository->countFailed())->toBe(0)
        ->and($repository->deleteFailed('x'))->toBe(1)
        ->and($repository->getRecent())->toBeInstanceOf(Collection::class);
});

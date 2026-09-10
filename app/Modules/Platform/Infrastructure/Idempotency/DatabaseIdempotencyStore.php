<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Idempotency;

use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Idempotency\IdempotencyRecord;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The store, backed by idempotency_keys.
 *
 * The unique index on (tenant, key, endpoint) is the arbiter for a race, not a
 * lock taken in PHP: two processes try to insert, one of them wins, and the
 * loser reads the winner's row and answers from it.
 */
final class DatabaseIdempotencyStore implements IdempotencyStore
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
    ) {}

    public function claim(string $key, string $endpoint, string $requestHash): ?IdempotencyRecord
    {
        $now = Date::now();

        // insertOrIgnore, not insert-and-catch: a unique violation aborts the
        // surrounding PostgreSQL transaction (SQLSTATE 25P02), so a keyed
        // operation running inside one could not recover from the race it is
        // supposed to handle. ON CONFLICT DO NOTHING lets the database
        // arbitrate without raising.
        $claimed = $this->table()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'idempotency_key' => $key,
            'endpoint' => $endpoint,
            'request_hash' => $requestHash,
            'locked_at' => $now,
            'expires_at' => $now->copy()->addHours($this->ttlHours()),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($claimed === 1) {
            return null;
        }

        // A row exists. If it has expired, take it over in place — one
        // conditional UPDATE, so two processes cannot both believe they did.
        $takenOver = $this->table()
            ->where('idempotency_key', $key)
            ->where('endpoint', $endpoint)
            ->where('expires_at', '<=', $now)
            ->update([
                'request_hash' => $requestHash,
                'response_status' => null,
                'response_body' => null,
                'locked_at' => $now,
                'completed_at' => null,
                'expires_at' => $now->copy()->addHours($this->ttlHours()),
                'updated_at' => $now,
            ]);

        if ($takenOver === 1) {
            return null;
        }

        $existing = $this->find($key, $endpoint);

        return $existing === null ? null : $this->toRecord($existing);
    }

    public function complete(string $key, string $endpoint, int $status, string $body): void
    {
        $this->table()
            ->where('idempotency_key', $key)
            ->where('endpoint', $endpoint)
            ->update([
                'response_status' => $status,
                'response_body' => $body,
                'locked_at' => null,
                'completed_at' => Date::now(),
                'updated_at' => Date::now(),
            ]);
    }

    public function release(string $key, string $endpoint): void
    {
        $this->table()
            ->where('idempotency_key', $key)
            ->where('endpoint', $endpoint)
            ->whereNull('completed_at')
            ->update([
                // An expired lock is a reusable key: a request that died
                // mid-flight must not hold the operation shut forever.
                'expires_at' => Date::now()->subSecond(),
                'locked_at' => null,
                'updated_at' => Date::now(),
            ]);
    }

    private function toRecord(object $row): IdempotencyRecord
    {
        return new IdempotencyRecord(
            key: (string) $row->idempotency_key,
            endpoint: (string) $row->endpoint,
            requestHash: (string) $row->request_hash,
            responseStatus: $row->response_status === null ? null : (int) $row->response_status,
            responseBody: $row->response_body === null ? null : (string) $row->response_body,
            inProgress: $row->completed_at === null,
        );
    }

    private function find(string $key, string $endpoint): ?object
    {
        return $this->table()
            ->where('idempotency_key', $key)
            ->where('endpoint', $endpoint)
            ->first();
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('idempotency_keys');
    }

    private function ttlHours(): int
    {
        return (int) Config::get('ventpay.idempotency.ttl_hours');
    }
}

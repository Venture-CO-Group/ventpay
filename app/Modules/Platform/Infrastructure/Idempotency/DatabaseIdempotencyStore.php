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
use RuntimeException;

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

    public function claim(string $key, string $operation, string $requestHash): ?IdempotencyRecord
    {
        $now = Date::now();
        $lockedUntil = $now->copy()->addSeconds($this->lockSeconds());

        // insertOrIgnore, not insert-and-catch: a unique violation aborts the
        // surrounding PostgreSQL transaction (SQLSTATE 25P02), so a keyed
        // operation running inside one could not recover from the race it is
        // supposed to handle. ON CONFLICT DO NOTHING lets the database
        // arbitrate without raising.
        $claimed = $this->table()->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'idempotency_key' => $key,
            'operation' => $operation,
            'request_hash' => $requestHash,
            'locked_until' => $lockedUntil,
            'expires_at' => $now->copy()->addHours($this->ttlHours()),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($claimed === 1) {
            return null;
        }

        // A row exists. Take it over in place when it has expired, or when a
        // process claimed it and died before answering — one conditional
        // UPDATE, so two processes cannot both believe they did.
        $takenOver = $this->scoped($key)
            ->where(function ($query) use ($now): void {
                $query->where('expires_at', '<=', $now)
                    ->orWhere(function ($stale) use ($now): void {
                        $stale->whereNull('completed_at')->where('locked_until', '<=', $now);
                    });
            })
            ->update([
                'operation' => $operation,
                'request_hash' => $requestHash,
                'response_status' => null,
                'response_body' => null,
                'response_headers' => null,
                'locked_until' => $lockedUntil,
                'completed_at' => null,
                'expires_at' => $now->copy()->addHours($this->ttlHours()),
                'updated_at' => $now,
            ]);

        if ($takenOver === 1) {
            return null;
        }

        $existing = $this->find($key);

        return $existing === null ? null : $this->toRecord($existing);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function complete(string $key, int $status, string $body, array $headers = []): void
    {
        $affected = $this->scoped($key)->update([
            'response_status' => $status,
            'response_body' => $body,
            'response_headers' => $headers === [] ? null : (string) json_encode($headers),
            'locked_until' => null,
            'completed_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);

        if ($affected === 0) {
            // Nothing was written where a response was expected. Silence here
            // would leave the key looking "in progress" until its lock expires,
            // and nobody would know why.
            throw new RuntimeException(
                "Could not record the response for the idempotent operation with key {$key}: no row matched."
            );
        }
    }

    public function release(string $key): void
    {
        $this->scoped($key)
            ->whereNull('completed_at')
            ->update([
                // An expired lock is a reusable key: a request that died
                // mid-flight must not hold the operation shut forever.
                'expires_at' => Date::now()->subSecond(),
                'locked_until' => null,
                'updated_at' => Date::now(),
            ]);
    }

    private function toRecord(object $row): IdempotencyRecord
    {
        /** @var array<string, string> $headers */
        $headers = $row->response_headers === null
            ? []
            : (array) json_decode((string) $row->response_headers, true);

        return new IdempotencyRecord(
            key: (string) $row->idempotency_key,
            operation: (string) $row->operation,
            requestHash: (string) $row->request_hash,
            responseStatus: $row->response_status === null ? null : (int) $row->response_status,
            responseBody: $row->response_body === null ? null : (string) $row->response_body,
            responseHeaders: $headers,
            inProgress: $row->completed_at === null,
        );
    }

    private function find(string $key): ?object
    {
        return $this->scoped($key)->first();
    }

    /**
     * Row level security already confines this to the bound tenant. The
     * explicit column is the second lock: if a session variable is ever lost —
     * a reconnect after a database restart — an unscoped UPDATE would touch
     * another tenant's row rather than none.
     */
    private function scoped(string $key): Builder
    {
        return $this->table()
            ->where('tenant_id', $this->tenants->id())
            ->where('idempotency_key', $key);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('idempotency_keys');
    }

    private function ttlHours(): int
    {
        return (int) Config::get('ventpay.idempotency.ttl_hours');
    }

    private function lockSeconds(): int
    {
        return (int) Config::get('ventpay.idempotency.lock_seconds');
    }
}

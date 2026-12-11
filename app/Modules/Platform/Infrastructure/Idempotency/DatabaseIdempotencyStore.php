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
use Illuminate\Support\Facades\Log;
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
    public function complete(string $key, string $requestHash, int $status, string $body, array $headers = []): void
    {
        // Bound to the claim's own fingerprint (HUMAN-QUEUE #157 review S1):
        // a claim that outlived its lock can be taken over by another
        // request, and the late first answer must not land under the
        // newcomer's fingerprint — that would replay it to the newcomer.
        $affected = $this->scoped($key)->where('request_hash', $requestHash)->update([
            'response_status' => $status,
            'response_body' => $body,
            'response_headers' => $headers === [] ? null : (string) json_encode($headers),
            'locked_until' => null,
            'completed_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);

        if ($affected === 0) {
            // Not a silent loss and not an error for THIS request: its
            // operation ran, and its own caller gets its answer. What happened
            // is that the claim outlived its lock and another request took the
            // key over (or it expired); that request answers for itself. Said
            // aloud, because a claim that outlives its lock is a handler slower
            // than `lock_seconds`, which is worth knowing.
            Log::warning('An idempotent operation finished after its claim was taken over; its answer was not stored.', [
                'operation_key_hash' => hash('sha256', $key),
            ]);
        }
    }

    public function release(string $key, string $requestHash): void
    {
        // Only this request's own claim: a request whose lock ran out must
        // not free the claim of the one that took it over while that one
        // is still running.
        $this->scoped($key)
            ->where('request_hash', $requestHash)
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

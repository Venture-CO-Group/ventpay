<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Idempotency\IdempotencyRecord;

/**
 * Remembers keyed operations and the responses they produced.
 *
 * In the database, not in a cache: the promise is that a repeat gets the same
 * response byte for byte, and a cache that can be evicted — or that one
 * process holds and another does not — cannot keep it.
 *
 * A key belongs to a tenant, not to an endpoint. One key means one operation.
 */
interface IdempotencyStore
{
    /**
     * Claim the key for this request, or report what is already there.
     *
     * Returns null when the claim succeeded and the caller should run the
     * operation.
     */
    public function claim(string $key, string $operation, string $requestHash): ?IdempotencyRecord;

    /**
     * Records the answer under the claim with this fingerprint — not under
     * whichever request holds the key by now.
     *
     * @param  array<string, string>  $headers
     */
    public function complete(string $key, string $requestHash, int $status, string $body, array $headers = []): void;

    /**
     * Give the key back, so a request that never produced an answer can be
     * retried rather than being answered with a lock forever. Only the claim
     * with this fingerprint: never one another request has taken over.
     */
    public function release(string $key, string $requestHash): void;
}

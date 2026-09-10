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
 */
interface IdempotencyStore
{
    /**
     * Claim the key for this request, or report what is already there.
     *
     * Returns null when the claim succeeded and the caller should run the
     * operation.
     */
    public function claim(string $key, string $endpoint, string $requestHash): ?IdempotencyRecord;

    public function complete(string $key, string $endpoint, int $status, string $body): void;

    /**
     * Give the key back, so a request that never produced an answer can be
     * retried rather than being answered with a lock forever.
     */
    public function release(string $key, string $endpoint): void;
}

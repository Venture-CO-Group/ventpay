<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * What a step-up is bound to (ADR 0005): one concrete request, and nothing
 * else. A challenge satisfied for a different operation, body, key, tenant or
 * world is not satisfied for this one.
 */
final readonly class StepUpBinding
{
    public function __construct(
        public string $tenantId,
        /** 'test' or 'live'. */
        public string $mode,
        /** The ventSSO subject of the session. */
        public string $subject,
        public string $operation,
        public string $idempotencyKey,
        /** SHA-256 of the canonical request body (`CanonicalBody`). */
        public string $bodyHash,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Idempotency;

/**
 * What the store knows about one keyed operation.
 */
final readonly class IdempotencyRecord
{
    /**
     * @param  array<string, string>  $responseHeaders
     */
    public function __construct(
        public string $key,
        public string $operation,
        public string $requestHash,
        public ?int $responseStatus = null,
        public ?string $responseBody = null,
        public array $responseHeaders = [],
        public bool $inProgress = false,
    ) {}

    public function isComplete(): bool
    {
        return $this->responseStatus !== null;
    }
}

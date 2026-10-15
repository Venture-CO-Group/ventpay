<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

/** One redacted line of the developer log, as the screen reads it. */
final readonly class ApiRequestLine
{
    public function __construct(
        public string $id,
        public string $at,
        public string $requestId,
        public ?string $clientId,
        public string $method,
        public string $path,
        public int $status,
        public int $latencyMs,
        public ?string $idempotencyKey,
        public ?string $country,
        public ?string $requestBody,
        public ?string $responseBody,
    ) {}
}

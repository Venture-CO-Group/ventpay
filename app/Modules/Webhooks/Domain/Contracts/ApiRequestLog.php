<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Webhooks\Domain\ApiRequestLogPage;

/**
 * The developer log of `/v1` requests (UI v2, U12), for the BOUND tenant and
 * mode. Everything stored has been through `ApiLogRedaction`; there is no
 * address column, only a country.
 */
interface ApiRequestLog
{
    public function record(
        string $requestId,
        ?string $clientId,
        string $method,
        string $path,
        int $status,
        int $latencyMs,
        ?string $idempotencyKey,
        ?string $requestBody,
        ?string $responseBody,
        ?string $country = null,
    ): void;

    /**
     * Newest first. `$status` is a class of response: `2xx`, `4xx`, `5xx`;
     * anything else is no filter.
     */
    public function page(?string $cursor = null, int $limit = 25, ?string $method = null, ?string $status = null): ApiRequestLogPage;
}

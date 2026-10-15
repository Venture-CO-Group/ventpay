<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\ApiRequestLine;
use App\Modules\Webhooks\Domain\ApiRequestLogPage;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use App\Modules\Webhooks\Domain\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final readonly class DatabaseApiRequestLog implements ApiRequestLog
{
    public function __construct(private DatabaseManager $database, private TenantContext $tenants) {}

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
    ): void {
        $this->table()->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'livemode' => $this->tenants->mode()->isLive(),
            'request_id' => mb_substr($requestId, 0, 64),
            'client_id' => $clientId === null ? null : mb_substr($clientId, 0, 64),
            'method' => mb_substr(strtoupper($method), 0, 10),
            'path' => mb_substr($path, 0, 255),
            'status' => max(100, min($status, 599)),
            'latency_ms' => max(0, $latencyMs),
            'idempotency_key' => $idempotencyKey,
            'country' => $country,
            'request_body' => $requestBody,
            'response_body' => $responseBody,
            'created_at' => Date::now(),
        ]);
    }

    public function page(?string $cursor = null, int $limit = 25, ?string $method = null, ?string $status = null): ApiRequestLogPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table()->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1);

        if ($method !== null && in_array(strtoupper($method), ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $query->where('method', strtoupper($method));
        }

        if (in_array($status, ['2xx', '3xx', '4xx', '5xx'], true)) {
            $from = (int) $status[0] * 100;
            $query->whereBetween('status', [$from, $from + 99]);
        }

        $position = KeysetCursor::decode($cursor);

        if ($position !== null) {
            $query->whereRaw('(created_at, id) < (?::timestamptz, ?::uuid)', [$position->at, $position->id]);
        }

        $rows = $query->get()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new ApiRequestLogPage(
            array_map(fn (object $row): ApiRequestLine => new ApiRequestLine(
                id: (string) $row->id,
                at: Carbon::parse((string) $row->created_at)->toIso8601String(),
                requestId: (string) $row->request_id,
                clientId: $row->client_id === null ? null : (string) $row->client_id,
                method: (string) $row->method,
                path: (string) $row->path,
                status: (int) $row->status,
                latencyMs: (int) $row->latency_ms,
                idempotencyKey: $row->idempotency_key === null ? null : (string) $row->idempotency_key,
                country: $row->country === null ? null : (string) $row->country,
                requestBody: $this->pretty($row->request_body),
                responseBody: $this->pretty($row->response_body),
            ), $rows),
            $more && $last !== null ? KeysetCursor::at((string) $last->created_at, (string) $last->id)->encode() : null,
        );
    }

    private function pretty(mixed $body): ?string
    {
        if (! is_string($body)) {
            return null;
        }

        $decoded = json_decode($body, true);

        return is_array($decoded)
            ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : $body;
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('api_request_logs');
    }
}

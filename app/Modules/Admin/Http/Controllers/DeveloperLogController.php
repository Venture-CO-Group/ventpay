<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Webhooks\Domain\ApiRequestLine;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeliveryLog;
use App\Modules\Webhooks\Domain\GatewayEventLine;
use App\Modules\Webhooks\Domain\WebhookDeliveryLine;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The developer log (UI v2, U12): what the tenant's apps sent to `/v1`, what
 * ventPay sent them, and what the gateway told ventPay — three read-only
 * lists on one screen, one shown at a time.
 *
 * `admin` and above, set on the route. Everything shown has been redacted by
 * the module that stores it; this controller adds nothing and reads nothing
 * from a table. The gateway events come through the Webhooks Domain, which
 * filters them to this tenant's own objects — that table has no tenant column.
 *
 * The replay is a separate, owner-only write (`WebhookReplayController`).
 */
final class DeveloperLogController
{
    private const TABS = ['requests', 'deliveries', 'events'];

    public function __invoke(
        Request $request,
        AdminScope $scope,
        ApiRequestLog $requests,
        WebhookDeliveryLog $deliveries,
        GatewayEvents $events,
    ): Response {
        $tenantId = $scope->sessionTenant();
        $tab = in_array($request->query('tab'), self::TABS, true) ? (string) $request->query('tab') : 'requests';

        if ($tenantId === null) {
            return Inertia::render('Developer', ['tenant' => null, 'tab' => $tab]);
        }

        $cursor = is_string($request->query('cursor')) ? $request->query('cursor') : null;
        $limit = PageSize::from($request->query('limit'));
        $filter = $this->word($request->query('filter'));

        $props = ['tenant' => $tenantId, 'tab' => $tab, 'filter' => $filter, 'items' => [], 'nextCursor' => null, 'replayed' => (bool) $request->session()->get('replayed', false)];

        $props = array_replace($props, $scope->forTenant($tenantId, function () use ($tab, $cursor, $limit, $filter, $requests, $deliveries, $events, $scope): array {
            if ($tab === 'requests') {
                $page = $requests->page($cursor, $limit, status: $filter);

                return [
                    'items' => array_map(fn (ApiRequestLine $line): array => [
                        'id' => $line->id, 'at' => $line->at, 'requestId' => $line->requestId, 'clientId' => $line->clientId,
                        'method' => $line->method, 'path' => $line->path, 'status' => $line->status, 'latencyMs' => $line->latencyMs,
                        'idempotencyKey' => $line->idempotencyKey, 'country' => $line->country,
                        'requestBody' => $line->requestBody, 'responseBody' => $line->responseBody,
                    ], $page->lines),
                    'nextCursor' => $page->nextCursor,
                ];
            }

            if ($tab === 'deliveries') {
                $page = $deliveries->page($cursor, $limit, $filter);

                return [
                    'items' => array_map(fn (WebhookDeliveryLine $line): array => [
                        'id' => $line->id, 'at' => $line->at, 'endpointId' => $line->endpointId, 'eventName' => $line->eventName,
                        'eventId' => $line->eventId, 'status' => $line->status, 'attempts' => $line->attempts,
                        'responseStatus' => $line->responseStatus, 'failure' => $line->failure, 'replayable' => $line->replayable,
                    ], $page->lines),
                    'nextCursor' => $page->nextCursor,
                ];
            }

            $page = $events->pageForTenant($scope->sessionTenant() ?? '', $scope->sessionMode()->isLive(), $filter, $cursor, $limit);

            return [
                'items' => array_map(fn (GatewayEventLine $line): array => [
                    'id' => $line->id, 'at' => $line->receivedAt, 'type' => $line->type, 'objectReference' => $line->objectReference,
                    'state' => $line->state, 'attempts' => $line->attempts, 'livemode' => $line->livemode,
                    'heldLive' => $line->heldLive, 'payload' => $line->payload,
                ], $page->lines),
                'nextCursor' => $page->nextCursor,
            ];
        }));

        return Inertia::render('Developer', $props);
    }

    /** A filter keyword: short, plain, or nothing. */
    private function word(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[a-z0-9_]{1,20}\z/', $value) === 1 ? $value : null;
    }
}

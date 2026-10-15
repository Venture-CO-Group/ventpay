<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Webhooks\Domain\Contracts\WebhookDeliveryLog;
use App\Modules\Webhooks\Domain\KeysetCursor;
use App\Modules\Webhooks\Domain\WebhookDeliveryLine;
use App\Modules\Webhooks\Domain\WebhookDeliveryPage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

final readonly class DatabaseWebhookDeliveryLog implements WebhookDeliveryLog
{
    /** Stopped by the customer_ref filter: `DatabaseWebhookDeadLetter` refuses to replay these. */
    private const NOT_REPLAYABLE = ['customer_ref_prefix_mismatch', 'customer_forgotten'];

    public function __construct(private DatabaseManager $database) {}

    public function page(?string $cursor = null, int $limit = 25, ?string $status = null): WebhookDeliveryPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->database->connection()->table('webhook_deliveries')
            ->orderByDesc('created_at')->orderByDesc('id')->limit($limit + 1);

        if (in_array($status, ['pending', 'delivered', 'dead_lettered'], true)) {
            $query->where('status', $status);
        }

        $position = KeysetCursor::decode($cursor);

        if ($position !== null) {
            $query->whereRaw('(created_at, id) < (?::timestamptz, ?::uuid)', [$position->at, $position->id]);
        }

        $rows = $query->get()->all();
        $more = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new WebhookDeliveryPage(
            array_map(fn (object $row): WebhookDeliveryLine => new WebhookDeliveryLine(
                id: (string) $row->id,
                endpointId: (string) $row->endpoint_id,
                eventName: (string) $row->event_name,
                eventId: (string) $row->event_id,
                status: (string) $row->status,
                attempts: (int) $row->attempts,
                responseStatus: $row->response_status === null ? null : (int) $row->response_status,
                failure: $row->failure === null ? null : (string) $row->failure,
                at: Carbon::parse((string) $row->created_at)->toIso8601String(),
                replayable: $row->status === 'dead_lettered' && ! in_array((string) $row->failure, self::NOT_REPLAYABLE, true),
            ), $rows),
            $more && $last !== null ? KeysetCursor::at((string) $last->created_at, (string) $last->id)->encode() : null,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final readonly class DatabaseWebhookDeadLetter implements WebhookDeadLetter
{
    /**
     * The failure codes `HttpWebhookSender::attempt()` uses to stop a
     * delivery the `customer_ref` filter refuses (HUMAN-QUEUE #101) —
     * `customer_ref_prefix_mismatch` and `customer_forgotten`. Neither is an
     * outage; resending either is handing a reference to an endpoint that
     * does not own it.
     *
     * @var list<string>
     */
    private const CUSTOMER_REF_FAILURES = ['customer_ref_prefix_mismatch', 'customer_forgotten'];

    public function __construct(
        private DatabaseManager $database,
        private AuditLog $audit,
        private CurrentActor $actors,
        private WebhookEndpoints $endpoints,
        private Authorization $authorization,
    ) {}

    public function resend(string $deliveryId): void
    {
        // Sending a tenant's events again is sending its customers' data
        // again (HUMAN-QUEUE #58).
        $this->authorization->require('admin', 'webhook_delivery.resend');

        $row = $this->deliveries()->where('id', $deliveryId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No webhook delivery {$deliveryId} in this tenant.");
        }

        if ((string) $row->status !== 'dead_lettered') {
            // A pending delivery is already coming back on its own, and a
            // delivered one would be a second copy. Refused rather than
            // quietly ignored: somebody typed this id for a reason, and
            // silence would leave them thinking it worked.
            throw new InvalidArgumentException(
                "Webhook delivery {$deliveryId} is {$row->status}, not dead lettered."
            );
        }

        if (! $this->endpoints->find((string) $row->endpoint_id)->active) {
            // It would go straight back to the dead letter on the next sweep,
            // having burned a rung — and the operator would be told it worked.
            // Refused where the person is standing.
            throw new InvalidArgumentException(
                "The endpoint for delivery {$deliveryId} is switched off; switch it on first."
            );
        }

        if (in_array((string) $row->failure, self::CUSTOMER_REF_FAILURES, true)) {
            // The same shape as the inactive-endpoint guard above, for the
            // same reason (security review, PR #96): this row did not die of
            // an outage, it died because the `customer_ref` filter decided
            // this endpoint does not own it — another app's reference
            // (`customer_ref_prefix_mismatch`), or a customer who no longer
            // exists (`customer_forgotten`). Resending it would hand that
            // reference to the endpoint anyway, the one thing the filter
            // exists to prevent; `HttpWebhookSender::attempt()` re-checks and
            // would stop it again, but refusing HERE tells the operator why,
            // rather than letting them believe the resend worked.
            throw new InvalidArgumentException(
                "Webhook delivery {$deliveryId} was stopped by the customer_ref filter ({$row->failure}); it cannot be resent."
            );
        }

        $this->deliveries()->where('id', $deliveryId)->update([
            'status' => 'pending',
            // The ladder measured an outage that somebody has now ended.
            'attempts' => 0,
            'next_attempt_at' => Date::now(),
            'dead_lettered_at' => null,
            'failure' => null,
            'updated_at' => Date::now(),
        ]);

        // A person decided to send this again. The trail says who, because the
        // consumer will ask why an event arrived two days late.
        $this->audit->record(
            action: 'webhook_delivery.resent',
            resourceType: 'webhook_delivery',
            resourceId: $deliveryId,
            actor: $this->actors->actor(),
            changes: ['event' => (string) $row->event_name, 'previous_attempts' => (int) $row->attempts],
        );
    }

    public function pending(int $limit = 50): array
    {
        return $this->deliveries()
            ->where('status', 'dead_lettered')
            ->orderBy('dead_lettered_at')
            ->limit(max(1, min($limit, 500)))
            ->get()
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'endpoint_id' => (string) $row->endpoint_id,
                'event_name' => (string) $row->event_name,
                'event_id' => (string) $row->event_id,
                'attempts' => (int) $row->attempts,
                'failure' => $row->failure === null ? null : (string) $row->failure,
                'dead_lettered_at' => (string) $row->dead_lettered_at,
            ])
            ->all();
    }

    private function deliveries(): Builder
    {
        return $this->database->connection()->table('webhook_deliveries');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Application;

use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use App\Modules\Webhooks\Infrastructure\RoutingEventProcessor;
use App\Support\Logging\SafeReason;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One stored event, processed away from the request that received it.
 *
 * Carries an id and nothing else. A job that carried the payload would be a
 * second copy of the provider's message, living in Redis, ageing — and the
 * row it came from is the one thing that is allowed to be the record.
 */
final class ProcessGatewayEvent implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Its own queue, worked ahead of the rest: money waits for nobody — a 3DS
     * challenge the customer just finished, a refund the provider settled —
     * and a slow report must not sit in front of it.
     */
    public const QUEUE = 'gateway-events';

    /**
     * Attempts here are the queue's, not the row's. Past them the event is a
     * dead letter with its raw body intact — replayable once the reason it
     * failed is fixed.
     */
    public int $tries = 5;

    public function __construct(public readonly string $gatewayEventId)
    {
        $this->onQueue(self::QUEUE);
    }

    public function handle(GatewayEventProcessor $processor): void
    {
        $processor->process($this->gatewayEventId);
    }

    /**
     * Growing waits, because the commonest reason to be here is a race: the
     * notification arrived before our own transaction committed. Retrying
     * immediately five times loses to it five times.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [5, 30, 120, 600];
    }

    /**
     * The dead letter (specifikáció 12.5).
     *
     * The raw body is still in `gateway_events` and is still exactly what the
     * provider sent, so the event is replayable once whatever broke is fixed.
     * What this records is why it could not be done now — which is the part
     * that would otherwise be lost with the worker process.
     */
    public function failed(Throwable $e): void
    {
        $reason = SafeReason::of($e);
        $events = app(GatewayEvents::class);

        // A Connect event naming an account no merchant holds is stored and
        // ignored once the creation race is over (ADR 0012 11.) — not a dead
        // letter, not an alert.
        if ($e instanceof UnresolvedGatewayObject) {
            $event = $events->find($this->gatewayEventId);

            if ($event !== null && RoutingEventProcessor::isConnectProvider($event->provider)) {
                $events->markIgnored($this->gatewayEventId);
                Log::warning('A Connect event names an account no merchant holds; ignored after its retries.', [
                    'gateway_event_id' => $this->gatewayEventId,
                    'type' => $event->type,
                ]);

                return;
            }
        }

        $events->markFailed($this->gatewayEventId, $reason);

        Log::error('A gateway event could not be processed.', [
            'gateway_event_id' => $this->gatewayEventId,
            'reason' => $reason,
        ]);

        $this->alarmIfDispute($events, $reason);
    }

    /**
     * HUMAN-QUEUE #92 (b): a dispute's own `respond_by` deadline keeps
     * running while it sits here, dead — the same generic line above would
     * say nothing about that, and reads no differently from a stuck
     * subscription sweep. A second, LOUDER entry, ids only: `Log::error`,
     * never the raw payload — the same rule every other alarm in this repo
     * follows, and the fourth prohibition's reason for existing at all: the
     * payload is a trigger, not a source of truth to echo back.
     */
    private function alarmIfDispute(GatewayEvents $events, string $reason): void
    {
        $event = $events->find($this->gatewayEventId);

        // Through the Domain contract, not a pattern match on the type
        // string (PR #91 review NIT): `GatewayEventProcessor::kindFor()` is
        // the same routing table `process()` itself uses, so this cannot
        // silently drift from it the day a type is added or renamed.
        if ($event === null || app(GatewayEventProcessor::class)->kindFor($event->type) !== GatewayObjectKind::Dispute) {
            return;
        }

        Log::error('A dispute event reached the dead letter; its respond_by deadline is still running.', [
            'gateway_event_id' => $event->id,
            'provider' => $event->provider,
            'type' => $event->type,
            'object_reference' => $event->objectReference,
            'reason' => $reason,
        ]);
    }
}

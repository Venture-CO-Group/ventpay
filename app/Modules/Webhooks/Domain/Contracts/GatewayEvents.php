<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Webhooks\Domain\GatewayEventPage;
use App\Modules\Webhooks\Domain\StoredEvent;

/**
 * The raw inbound events, and the work state beside them (specifikáció 12.5).
 *
 * The order the interface implies is the order that matters: a verified event
 * is stored before it is understood, and understood only after it is stored.
 * An event dropped between the signature check and the database is an event
 * nobody can ever explain.
 */
interface GatewayEvents
{
    /**
     * Stores one verified event, exactly as it arrived.
     *
     * Returns null when the provider has sent this event before — which is
     * normal, not an error. The caller answers 200 either way and queues
     * nothing the second time.
     *
     * @param  bool  $livemode  the world of the secret that verified the
     *                          signature (ADR 0004 §7), never the payload's —
     *                          no default: every caller says which
     */
    public function record(string $provider, GatewayEvent $event, string $payload, bool $livemode): ?StoredEvent;

    public function find(string $id): ?StoredEvent;

    /**
     * Records that the event was handled, and for which tenant.
     *
     * `$objectVersionAt` is the provider's own moment for the object as we saw
     * it, kept so a late delivery cannot push an older version over a newer
     * one.
     */
    public function markProcessed(string $id, ?string $tenantId, ?string $objectVersionAt): void;

    /**
     * An event of a type we have no handler for. Stored, left alone, no alarm.
     */
    public function markIgnored(string $id): void;

    /**
     * Whether a processed event already carries a state of this object that is
     * at least as new (specifikáció 12.5, point 5).
     *
     * Events arrive out of order, and the provider's own clock is the only one
     * that can put them back in it. Ours cannot: every replay would look newer
     * than everything before it.
     *
     * Strictly newer, and never this event itself. Equal timestamps are
     * ordinary — the provider's clock counts seconds — and treating equal as
     * newer drops the second of two events that share one.
     */
    public function newerProcessedExists(
        string $id,
        string $provider,
        string $objectReference,
        ?string $providerCreatedAt
    ): bool;

    public function markFailed(string $id, string $error): void;

    /**
     * Puts a dead letter back in the queue's way.
     *
     * A replay, not a rewrite: the raw body is untouched and the processor
     * asks the provider again, so what gets applied is the state now — not
     * the state the event described whenever it was sent.
     *
     * @return list<string> the ids that were reopened
     */
    public function reopen(?string $id = null): array;

    /**
     * The live events held while live payments were off (HUMAN-QUEUE #136
     * (b)): stored, verified, still pending — oldest first.
     *
     * @return list<string>
     */
    public function heldLive(): array;

    /**
     * The stored events that are about THIS tenant's objects, in the bound
     * world, newest first — the one read the admin screens have of a table
     * that carries no tenant column.
     *
     * An event is the tenant's when the processing row resolved it to them, or
     * when the object it names (or, for an event that names an object nobody
     * has claimed, the object it is related to) is claimed by them in the
     * object-owner register. An event nobody owns is nobody's to see. The
     * payload is the redacted one, redacted again on the way out.
     *
     * `$state`: pending, processed, ignored, failed — or `held`, a live event
     * still waiting after the hour `heldLive()` allows; anything else is no
     * filter.
     */
    public function pageForTenant(string $tenantId, bool $livemode, ?string $state = null, ?string $cursor = null, int $limit = 25): GatewayEventPage;
}

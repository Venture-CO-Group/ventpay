<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

/**
 * Getting what happened out of the building (specifikáció 19.2).
 */
interface WebhookSender
{
    /**
     * Record a delivery for every endpoint that wants this event.
     *
     * Records rather than sends: the HTTP call happens on its own queue, so a
     * slow consumer cannot hold up whatever raised the event. And recording
     * first is what makes a retry possible at all — a send that fails before
     * anything is written is a promise nobody can keep.
     *
     * @param  array<string, mixed>  $payload
     */
    public function fanOut(string $eventName, array $payload, string $eventId): int;

    /**
     * Attempt every delivery that is due, once each.
     *
     * @return int how many were delivered
     */
    public function deliverDue(?int $batch = null): int;
}

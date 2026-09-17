<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

/**
 * What happens to a delivery the ladder gave up on (specifikáció 19.2).
 */
interface WebhookDeadLetter
{
    /**
     * Return a dead-lettered delivery to the queue, with its attempts reset.
     *
     * Reset, because the ladder measures a consumer's outage and the outage is
     * over — somebody looked and fixed it. Carrying the old count forward
     * would give the repaired endpoint one attempt before being declared dead
     * again.
     */
    public function resend(string $deliveryId): void;

    /**
     * Deliveries nobody has rescued, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(int $limit = 50): array;
}

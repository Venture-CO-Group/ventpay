<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Webhooks\Domain\ProbeResult;
use InvalidArgumentException;

/**
 * A synchronous try-it-now for a webhook endpoint (ADR 0003 §2 step 7).
 *
 * Deliberately NOT `fanOut`/`deliverDue`: the wizard screen is waiting for an
 * answer, there is no retry, and nothing of it is kept in `webhook_deliveries`
 * — a probe is not a delivery, and letting it compete for the retry ladder's
 * attention would be the dead letter of an event nobody ever subscribed to.
 *
 * It signs with the SAME `EndpointSecret` and checks the SAME
 * `OutboundAddresses` guard the real delivery path uses — a probe that passed
 * under a looser rule would prove nothing about what actually ships.
 */
interface WebhookProbe
{
    /**
     * `$setupId` is the wizard's own reference, carried in the payload for a
     * consumer's logs to correlate against; null outside the wizard.
     *
     * @throws InvalidArgumentException when no such endpoint exists in this
     *                                  tenant
     */
    public function probe(string $endpointId, ?string $setupId = null): ProbeResult;
}

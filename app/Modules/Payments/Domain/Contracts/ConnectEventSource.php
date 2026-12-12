<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;

/**
 * A provider's Connect webhook (ADR 0012 11.): events about merchants'
 * connected accounts, on their own endpoint and signing secret.
 *
 * Separate from the platform webhook on purpose: a platform event re-posted to
 * the Connect endpoint (or the other way round) fails the signature, and a
 * parsed Connect event always names the connected account it is about.
 */
interface ConnectEventSource
{
    /**
     * @param  array<string, string>  $headers
     */
    public function verifyConnectWebhook(string $payload, array $headers): WebhookVerification;

    /**
     * The event, its object reference being the connected account for the
     * account events. Throws InvalidArgumentException for an event that does
     * not name a well-formed account.
     */
    public function parseConnectEvent(string $payload): GatewayEvent;
}

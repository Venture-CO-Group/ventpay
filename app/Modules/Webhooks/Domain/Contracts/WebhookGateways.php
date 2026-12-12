<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Payments\Domain\Contracts\ConnectEventSource;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;

/**
 * Which adapter answers for a named provider.
 *
 * A contract rather than a direct call into Payments' factory, because that
 * factory is Infrastructure and this module may not reach into it. What
 * Webhooks needs is narrower anyway: a name in, a gateway out, and an
 * exception when the name is one we cannot serve.
 */
interface WebhookGateways
{
    /**
     * @throws \RuntimeException when no adapter answers for this provider, or
     *                           its live switch is off
     */
    public function for(string $provider): PaymentGateway;

    /**
     * The deployment's Connect event source (ADR 0012 11.). Merchants live on
     * the platform's provider, so only the configured one qualifies, and only
     * if it has the `connect` capability. Throws RuntimeException otherwise.
     */
    public function connectFor(string $provider): ConnectEventSource;
}

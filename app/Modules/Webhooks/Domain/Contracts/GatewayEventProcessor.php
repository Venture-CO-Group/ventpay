<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

interface GatewayEventProcessor
{
    /**
     * Works out what one stored event means, by asking the provider.
     *
     * Throws when it cannot finish — an object we have no record of yet, a
     * provider that would not answer. Both are usually races, both are worth
     * retrying, and neither may be silently swallowed: an event that
     * disappears between the 200 and the ledger is the failure this whole
     * arrangement exists to prevent.
     */
    public function process(string $gatewayEventId): void;
}

<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;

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

    /**
     * Which kind of object a type names, from the same routing table
     * `process()` itself uses — never guessed at by pattern-matching the
     * type string. Null for a type this processor does not act on (PR #91
     * review NIT: `ProcessGatewayEvent`'s dead-letter alarm asks this rather
     * than checking whether the type happens to contain a word).
     */
    public function kindFor(string $type): ?GatewayObjectKind;
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\GatewayObjectOwner;

/**
 * The answer to "whose is this provider reference?" (HUMAN-QUEUE #23).
 *
 * It exists because an inbound webhook is the one caller in the system with no
 * tenant: it arrives unauthenticated, names an opaque reference, and every
 * table that could identify it is behind row level security. The lookup is
 * deliberately outside that boundary and deliberately thin — see the
 * migration.
 */
interface GatewayObjectOwners
{
    /**
     * Records the reference as the bound tenant's. Called once, when the
     * object is created at the provider; a second call for the same reference
     * changes nothing.
     */
    public function claim(string $reference, GatewayObjectKind $kind): void;

    /**
     * Reads without a tenant bound — that is the whole point.
     */
    public function find(string $provider, string $reference): ?GatewayObjectOwner;
}

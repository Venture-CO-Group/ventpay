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
    /**
     * `$provider`: the gateway that made the object. Omitted, the bound
     * tenant's active one — right for a new object, wrong for one that belongs
     * to a payment made before the tenant moved gateways, so those callers
     * name it (owner decision, 2026-11-01).
     */
    public function claim(string $reference, GatewayObjectKind $kind, ?string $provider = null): void;

    /**
     * Reads without a tenant bound — that is the whole point.
     */
    public function find(string $provider, string $reference): ?GatewayObjectOwner;

    /**
     * The same question for many references at once.
     *
     * The reconciliation asks it for every movement on the provider's ledger,
     * and that ledger is the whole platform's: one query per movement is a
     * million single-row lookups a night for a deployment of any size. The
     * answer is keyed by reference; a reference nobody claims is absent rather
     * than null, so a caller cannot mistake "not asked" for "not claimed".
     *
     * @param  list<string>  $references
     * @return array<string, GatewayObjectOwner>
     */
    public function findMany(string $provider, array $references): array;
}

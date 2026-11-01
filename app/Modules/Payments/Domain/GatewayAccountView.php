<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain;

use Illuminate\Support\Carbon;

/**
 * A provider account as the connectors screen shows it. The provider's own
 * identifiers (`acct_…`, `we_…`) are not here: nothing on the screen needs
 * them, and the payments screen keeps its `pi_…` in the database too.
 */
final readonly class GatewayAccountView
{
    public function __construct(
        public string $id,
        public string $provider,
        public string $displayName,
        public bool $livemode,
        /** Where the credential comes from: 'env' until the KMS is live (HUMAN-QUEUE #22). */
        public string $credentialSource,
        public bool $webhookConfigured,
        public ?Carbon $verifiedAt,
        /** Switched off for new charges by the owner, and since when (HUMAN-QUEUE #71 b). */
        public ?Carbon $newChargesStoppedAt = null,
        public ?string $newChargesStoppedReason = null,
        /** The last connection test: when, and its `ConnectionOutcome` code (UI v2 U8). */
        public ?Carbon $lastCheckedAt = null,
        public ?string $lastCheckOutcome = null,
        /** Every stop and resume on this account, oldest first. */
        /** @var list<StopInterval> */
        public array $stops = [],
        /**
         * The tenant's activated gateway for this world (owner decision,
         * 2026-11-01): new charges and new cards go through it. No active
         * account in a world means the configured driver.
         */
        public bool $active = false,
    ) {}
}

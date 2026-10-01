<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use Illuminate\Support\Carbon;

/**
 * One attempt to wire a family application into a tenant, as the rest of the
 * system reads it (ADR 0003 §2).
 *
 * The signing key itself is never a field here — only `signingKeyVersion`
 * and `signingKeyRevealedAt`, which say THAT it was read and when, never
 * what it was.
 */
final readonly class IntegrationSetup
{
    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $planAllowList
     * @param  list<string>  $eventNames
     */
    public function __construct(
        public string $id,
        public SetupState $state,
        public int $version,
        public ?string $appName,
        public ?string $customerRefPrefix,
        public array $scopes,
        public ?array $planAllowList,
        public ?string $serviceClientId,
        public ?string $webhookEndpointId,
        public array $eventNames,
        public ?int $signingKeyVersion,
        public ?Carbon $signingKeyRevealedAt,
        public ?string $probeOutcome,
        public ?Carbon $completedAt,
        public ?Carbon $abandonedAt,
        public ?string $abandonReason,
        public Carbon $createdAt,
    ) {}

    public function isAbandoned(): bool
    {
        return $this->state === SetupState::Abandoned;
    }
}

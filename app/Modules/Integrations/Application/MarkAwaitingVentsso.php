<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 8, first half: the owner's attestation is still
 * outstanding.
 */
final readonly class MarkAwaitingVentsso
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $setupId, int $expectedVersion, string $actor): IntegrationSetup
    {
        return $this->setups->markAwaitingVentsso($setupId, $expectedVersion, $actor);
    }
}

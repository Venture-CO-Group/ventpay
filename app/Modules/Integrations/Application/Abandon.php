<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * Gives up, with a reason and the compensations.
 */
final readonly class Abandon
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $setupId, int $expectedVersion, string $reason, string $actor): IntegrationSetup
    {
        return $this->setups->abandon($setupId, $expectedVersion, $reason, $actor);
    }
}

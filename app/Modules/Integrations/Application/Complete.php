<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 8, second half: the owner attests the ventSSO client now
 * exists.
 */
final readonly class Complete
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $setupId, int $expectedVersion, string $actor): IntegrationSetup
    {
        return $this->setups->complete($setupId, $expectedVersion, $actor);
    }
}

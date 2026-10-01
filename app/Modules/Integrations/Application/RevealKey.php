<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\RevealedSigningKey;

/**
 * ADR 0003 §2 step 6: the ONE reveal of the endpoint's original key.
 */
final readonly class RevealKey
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $setupId, int $expectedVersion, string $actor): RevealedSigningKey
    {
        return $this->setups->revealKey($setupId, $expectedVersion, $actor);
    }
}

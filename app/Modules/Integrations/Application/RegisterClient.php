<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 4: the `service_clients` row, `pending_ventsso`.
 */
final readonly class RegisterClient
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $setupId, int $expectedVersion, string $clientId, string $actor): IntegrationSetup
    {
        return $this->setups->registerClient($setupId, $expectedVersion, $clientId, $actor);
    }
}

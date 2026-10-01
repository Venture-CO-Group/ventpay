<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 1: the app's name and its `customer_ref` prefix.
 */
final readonly class StartSetup
{
    public function __construct(private IntegrationSetups $setups) {}

    public function __invoke(string $appName, string $customerRefPrefix, string $actor): IntegrationSetup
    {
        return $this->setups->start($appName, $customerRefPrefix, $actor);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 5: the webhook endpoint, filtered to this setup's prefix.
 */
final readonly class RegisterEndpoint
{
    public function __construct(private IntegrationSetups $setups) {}

    /**
     * @param  list<string>  $eventNames
     */
    public function __invoke(
        string $setupId,
        int $expectedVersion,
        string $url,
        array $eventNames,
        ?string $description,
        string $actor,
    ): IntegrationSetup {
        return $this->setups->registerEndpoint($setupId, $expectedVersion, $url, $eventNames, $description, $actor);
    }
}

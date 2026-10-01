<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Application;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;

/**
 * ADR 0003 §2 step 2: the scope list and the plan allow-list.
 */
final readonly class ChooseScopes
{
    public function __construct(private IntegrationSetups $setups) {}

    /**
     * @param  list<string>  $scopes
     * @param  list<string>|null  $planAllowList
     */
    public function __invoke(
        string $setupId,
        int $expectedVersion,
        array $scopes,
        ?array $planAllowList,
        string $actor,
    ): IntegrationSetup {
        return $this->setups->chooseScopes($setupId, $expectedVersion, $scopes, $planAllowList, $actor);
    }
}

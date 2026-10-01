<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Providers;

use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Infrastructure\DatabaseIntegrationSetups;
use App\Providers\ModuleServiceProvider;

/**
 * The self-service integration wizard (ADR 0003) — the eighteenth ventPay
 * module. Behind `WIZARD_ENABLED`, false by default (CLAUDE.md 6); nothing
 * here flips it.
 */
final class IntegrationsServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            IntegrationSetups::class => DatabaseIntegrationSetups::class,
        ];
    }
}

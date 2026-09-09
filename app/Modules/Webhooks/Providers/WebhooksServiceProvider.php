<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Webhooks module — Raw inbound events, outbound delivery, retry and dead letter.
 */
final class WebhooksServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

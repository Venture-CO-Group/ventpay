<?php

declare(strict_types=1);

namespace App\Modules\Payments\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Payments module — Gateway abstraction, payment intents, refunds, disputes and mandates.
 */
final class PaymentsServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

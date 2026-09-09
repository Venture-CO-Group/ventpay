<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Providers;

use App\Providers\ModuleServiceProvider;

/**
 * Invoicing module — Invoicer abstraction and fiscal documents. Never mints a fiscal number itself.
 */
final class InvoicingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [];
    }
}

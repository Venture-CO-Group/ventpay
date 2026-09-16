<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Providers;

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Infrastructure\DatabaseFiscalIssuance;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Providers\ModuleServiceProvider;

/**
 * Invoicing module — Fiscal documents through an external invoicer, PDF archiving.
 */
final class InvoicingServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            FiscalIssuance::class => DatabaseFiscalIssuance::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        $this->app->scoped(
            Invoicer::class,
            fn ($app): Invoicer => $app->make(InvoicerFactory::class)->make()
        );
    }
}

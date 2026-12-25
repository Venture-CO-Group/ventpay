<?php

declare(strict_types=1);

namespace App\Modules\Tax\Providers;

use App\Modules\Tax\Domain\Contracts\CustomerEvidence;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Infrastructure\DatabaseTaxDeterminations;
use App\Modules\Tax\Infrastructure\DatabaseTaxRates;
use App\Modules\Tax\Infrastructure\GatheredCustomerEvidence;
use App\Modules\Tax\Infrastructure\RuleTaxEngine;
use App\Modules\Tax\Infrastructure\ViesFactory;
use App\Providers\ModuleServiceProvider;

/**
 * Tax module — Tax determination, OSS, reverse charge, VIES and evidence collection.
 */
final class TaxServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            TaxEngine::class => RuleTaxEngine::class,
            TaxRates::class => DatabaseTaxRates::class,
            TaxDeterminations::class => DatabaseTaxDeterminations::class,
            CustomerEvidence::class => GatheredCustomerEvidence::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        $this->app->scoped(Vies::class, fn ($app): Vies => $app->make(ViesFactory::class)->make());
    }
}

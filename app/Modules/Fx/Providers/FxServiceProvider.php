<?php

declare(strict_types=1);

namespace App\Modules\Fx\Providers;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\Contracts\FxSourceCheck;
use App\Modules\Fx\Domain\Contracts\FxRateWatch;
use App\Modules\Fx\Infrastructure\DatabaseFxRates;
use App\Modules\Fx\Infrastructure\DatabaseFxSourceCheck;
use App\Modules\Fx\Infrastructure\FxProviderFactory;
use App\Modules\Fx\Infrastructure\RateTableFx;
use App\Providers\ModuleServiceProvider;

/**
 * Fx module — MNB exchange rates, quotation moments, stale-rate handling.
 */
final class FxServiceProvider extends ModuleServiceProvider
{
    /**
     * @return array<class-string, class-string>
     */
    public function contractBindings(): array
    {
        return [
            Fx::class => RateTableFx::class,
            FxRates::class => DatabaseFxRates::class,
            FxSourceCheck::class => DatabaseFxSourceCheck::class,
            FxRateWatch::class => DatabaseFxRates::class,
        ];
    }

    public function register(): void
    {
        parent::register();

        $this->app->scoped(
            FxProvider::class,
            fn ($app): FxProvider => $app->make(FxProviderFactory::class)->make()
        );
    }
}

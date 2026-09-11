<?php

declare(strict_types=1);

namespace App\Modules\Fx\Providers;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Infrastructure\FxProviderFactory;
use App\Providers\ModuleServiceProvider;

/**
 * Fx module — MNB exchange rates, quotation moments, stale-rate handling.
 */
final class FxServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        $this->app->scoped(
            FxProvider::class,
            fn ($app): FxProvider => $app->make(FxProviderFactory::class)->make()
        );
    }
}

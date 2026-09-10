<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ModuleRegistry;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ModuleRegistry::class);
    }

    public function boot(): void
    {
        //
    }
}

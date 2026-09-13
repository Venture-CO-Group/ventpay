<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\ModuleRegistry;
use Illuminate\Support\ServiceProvider;

final class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // A stack trace carries every argument of every frame, including the
        // `Authorization: Bearer sk_live_…` header array handed to the HTTP
        // client. Monolog's default formatter prints `Array` and hides it, but
        // that is the formatter's accident: Sentry, Ignition, `dd()` and any
        // reporter that serialises trace arguments would print the key.
        //
        // Set here as well as in docker/php/ventpay.ini, because the ini only
        // reaches the container image — not a developer's machine, not CI, and
        // not a worker started outside it. The trace itself stays; only the
        // arguments go.
        ini_set('zend.exception_ignore_args', '1');

        $this->app->singleton(ModuleRegistry::class);
    }

    public function boot(): void
    {
        //
    }
}

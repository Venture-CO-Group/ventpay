<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\Logging\SafeExceptionHandler;
use App\Support\Logging\SafeFailedJobProvider;
use App\Support\Logging\SafeHorizonJobRepository;
use App\Support\Logging\SafeLogManager;
use App\Support\ModuleRegistry;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Queue\Failed\CountableFailedJobProvider;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Queue\Failed\PrunableFailedJobProvider;
use Illuminate\Support\ServiceProvider;
use Laravel\Horizon\Contracts\JobRepository;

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

        // HUMAN-QUEUE #81 (b): two rebinds, overwriting what the framework's
        // own base providers already registered. Safe to overwrite here —
        // this provider is the first one bootstrap/providers.php lists, and
        // nothing resolves either binding before a provider's `register()`
        // runs.
        //
        // `LogServiceProvider` bound the plain `LogManager`; this one carries
        // the emergency-logger and default-formatter fix (SafeLogManager's
        // own docblock says why).
        $this->app->singleton('log', fn ($app): SafeLogManager => new SafeLogManager($app));

        // `ApplicationBuilder::withExceptions()` in bootstrap/app.php hard-
        // codes the concrete `Illuminate\Foundation\Exceptions\Handler` — not
        // something bootstrap/app.php itself can override — so the only seam
        // is rebinding the interface here, to a subclass. The `afterResolving`
        // hook that call registered still fires: Laravel's container matches
        // it by `instanceof`, and `SafeExceptionHandler` is one.
        $this->app->singleton(ExceptionHandler::class, SafeExceptionHandler::class);

        // HUMAN-QUEUE #81 (a): `extend()`, not `singleton()` — the config-
        // driven choice of failed-job driver (`config/queue.php`) and
        // Horizon's own binding both stay exactly as they were; this only
        // wraps whatever they build. Works whenever `extend()` runs relative
        // to the original `bind`/`singleton` call — Laravel applies it at
        // resolution time either way.
        $this->app->extend(
            'queue.failer',
            fn (FailedJobProviderInterface&CountableFailedJobProvider&PrunableFailedJobProvider $service): SafeFailedJobProvider => new SafeFailedJobProvider($service),
        );

        $this->app->extend(
            JobRepository::class,
            fn (JobRepository $service): SafeHorizonJobRepository => new SafeHorizonJobRepository($service),
        );
    }

    public function boot(): void
    {
        //
    }
}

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
use Illuminate\Support\Facades\URL;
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
        // own base providers (`LogServiceProvider`) or `bootstrap/app.php`
        // (`ApplicationBuilder::withExceptions()`) already bound. Safe
        // regardless of provider order or of whether the original binding was
        // already resolved once: `Container::bind()` (which `singleton()`
        // calls) drops any cached instance for the abstract before recording
        // the new one — `dropStaleInstances()` — so the NEXT resolution
        // always gets this class, not the framework's. That matters here
        // because the ordering claim this comment used to make was false —
        // `HandleExceptions` (a bootstrapper that runs before
        // `bootstrap/providers.php` is even read) resolves
        // `ExceptionHandler::class` itself on a fatal error or an uncaught
        // exception during boot, i.e. before this provider's own
        // `register()` has had a chance to run at all — this provider being
        // first in that list only decides who wins if two APPLICATION
        // providers raced for the same abstract, which is not what is
        // happening here.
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
        // it by `instanceof`, and `SafeExceptionHandler` is one. Safe even if
        // `HandleExceptions` already resolved the original `Handler` once
        // during boot (see the rebind above) — `dropStaleInstances()` means
        // the next resolution is ours.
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
        // Production: every absolute URL (the OIDC redirect URI, sign-in
        // links) is built from APP_URL over https, never from what a request
        // claims to be.
        if ($this->app->environment('production')) {
            URL::forceRootUrl((string) config('app.url'));
            URL::forceScheme('https');
        }
    }
}

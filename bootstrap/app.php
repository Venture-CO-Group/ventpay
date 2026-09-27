<?php

declare(strict_types=1);

use App\Modules\Admin\Http\Middleware\BindSessionTenant;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Http\Middleware\RequireScope;
use App\Modules\Platform\Http\Middleware\RequireIdempotencyKey;
use App\Modules\Platform\Http\Middleware\ScopeTenant;
use App\Modules\Platform\Http\Middleware\StartTrace;
use App\Modules\Platform\Http\Middleware\ThrottleByTenant;
use App\Modules\Platform\Http\Problem\Problem;
use App\Modules\Platform\Http\Problem\ProblemRenderer;
use App\Support\E2e\E2eRoutes;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // Its own file, because the admin interface is a different
            // contract from `/v1`: the API cannot break, the screens change
            // whenever the screens change.
            Route::group([], base_path('routes/admin.php'));

            // The end-to-end login: testing environment AND the e2e switch,
            // or the file is never read (owner's decision, 2026-09-24).
            if (E2eRoutes::shouldRegister((string) app()->environment(), config('ventpay.e2e.enabled'))) {
                Route::group([], base_path('routes/e2e.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Every request gets its own trace id, before anything else can fail.
        $middleware->prepend(StartTrace::class);

        $middleware->alias([
            // Binds the caller's tenant, and tells PostgreSQL, for one request.
            'tenant.scope' => ScopeTenant::class,
            // Every state-changing request carries a key, and a repeat gets the
            // first answer instead of a second charge.
            'idempotency' => RequireIdempotencyKey::class,
            // What the caller is allowed to do. Without it a token that names
            // a tenant can do anything inside it.
            'scope' => RequireScope::class,
            // Laravel's throttle runs ahead of route middleware by priority,
            // so a per-tenant limit needs one that does not.
            'throttle.tenant' => ThrottleByTenant::class,
            // Who is looking at the admin interface — and the refusal when
            // ventSSO cannot say. It does not authenticate; it reads what the
            // OIDC callback put in the session.
            'admin.session' => RequireAdminSession::class,
            'admin.tenant' => BindSessionTenant::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One error shape for the whole API: RFC 7807, with the trace id that
        // the logs and the audit rows carry.
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));

        $exceptions->context(fn (): array => ['trace_id' => Problem::traceId()]);

        // A database error, WITHOUT what it was bound to (HUMAN-QUEUE #69). A
        // QueryException's message carries the bound values, and the driver's
        // own message can too ("Key (email)=(…) already exists"): an e-mail, a
        // name, a VAT number would go into the log with it. The statement's
        // template and the SQLSTATE are enough to find the fault.
        $exceptions->report(function (QueryException $e): false {
            Log::error('A database statement failed.', [
                'exception' => QueryException::class,
                'sqlstate' => (string) $e->getCode(),
                'connection' => $e->getConnectionName(),
                'sql' => $e->getSql(),
                'trace_id' => Problem::traceId(),
            ]);

            return false;
        });
    })->create();

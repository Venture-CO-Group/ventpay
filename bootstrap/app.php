<?php

declare(strict_types=1);

use App\Http\Middleware\TrustEdgeProxies;
use App\Http\Problem\Problem;
use App\Http\Problem\ProblemRenderer;
use App\Modules\Admin\Http\Middleware\BindSessionTenant;
use App\Modules\Admin\Http\Middleware\RequireActiveTenant;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Http\Middleware\BindTokenProduct;
use App\Modules\Identity\Http\Middleware\RequireScope;
use App\Modules\Integrations\Http\Middleware\RequireWizardEnabled;
use App\Modules\Payments\Http\Middleware\SeparateHostedOnboardingOrigin;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Platform\Http\Middleware\ChooseReportingWorld;
use App\Modules\Platform\Http\Middleware\RequireIdempotencyKey;
use App\Modules\Platform\Http\Middleware\ScopeTenant;
use App\Modules\Platform\Http\Middleware\SetRequestLocale;
use App\Modules\Platform\Http\Middleware\StartTrace;
use App\Modules\Platform\Http\Middleware\ThrottleByTenant;
use App\Modules\Webhooks\Http\Middleware\LogApiRequest;
use App\Support\E2e\E2eRoutes;
use App\Support\Logging\SafeReason;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        then: function (): void {
            // `/up` and `/health` in the family's health format; no
            // middleware group, so no session and no cookie.
            Route::group([], base_path('routes/health.php'));

            // Its own file, because the admin interface is a different
            // contract from `/v1`: the API cannot break, the screens change
            // whenever the screens change.
            Route::group([], base_path('routes/admin.php'));

            // The public ÁSZF pages: no middleware group, so no session and
            // no cookie (HUMAN-QUEUE #113, 2026-10-28).
            Route::group([], base_path('routes/legal.php'));

            // The payment-link page (Connect V4c): no middleware group either
            // — a token page sets no cookie (ADR 0007).
            Route::group([], base_path('routes/pay.php'));

            // The end-to-end login: testing environment AND the e2e switch,
            // or the file is never read (owner's decision, 2026-09-24).
            if (E2eRoutes::shouldRegister((string) app()->environment(), config('ventpay.e2e.enabled'))) {
                Route::group([], base_path('routes/e2e.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Behind the trust-box edge Caddy: X-Forwarded-* believed from
        // TRUSTED_PROXIES only (the edge's fixed /32), never from anyone else.
        $middleware->replace(TrustProxies::class, TrustEdgeProxies::class);

        // Every request gets its own trace id, before anything else can fail.
        $middleware->prepend(StartTrace::class);
        // The hosted onboarding on its own origin, and nothing else there
        // (owner decision 2026-12-12, ADR 0012 7.): before routing and sessions.
        $middleware->append(SeparateHostedOnboardingOrigin::class);
        // The response's language, before anything writes a message.
        $middleware->append(SetRequestLocale::class);
        // The language picker writes this cookie from the browser, so it is
        // never encrypted — and it carries nothing but a two-letter code.
        $middleware->encryptCookies(except: [SetRequestLocale::COOKIE]);

        $middleware->alias([
            // Binds the caller's tenant, and tells PostgreSQL, for one request.
            'tenant.scope' => ScopeTenant::class,
            // A report's world: live unless asked for test (ADR 0004 §8).
            'reporting.world' => ChooseReportingWorld::class,
            // Every state-changing request carries a key, and a repeat gets the
            // first answer instead of a second charge.
            'idempotency' => RequireIdempotencyKey::class,
            // What the caller is allowed to do. Without it a token that names
            // a tenant can do anything inside it.
            'scope' => RequireScope::class,
            // A client bound to one product's tokens stays inside it (M6.15).
            'token.product' => BindTokenProduct::class,
            // U12: the redacted developer log of /v1 requests, inside the tenant scope.
            'api.log' => LogApiRequest::class,
            // Laravel's throttle runs ahead of route middleware by priority,
            // so a per-tenant limit needs one that does not.
            'throttle.tenant' => ThrottleByTenant::class,
            // Who is looking at the admin interface — and the refusal when
            // ventSSO cannot say. It does not authenticate; it reads what the
            // OIDC callback put in the session.
            'admin.session' => RequireAdminSession::class,
            'admin.tenant' => BindSessionTenant::class,
            // HUMAN-QUEUE #80 (a): every admin write that moves money or
            // changes billing state — never a read — sits behind this, ONE
            // central guard rather than a check copied into each controller.
            'admin.tenant.active' => RequireActiveTenant::class,
            // ADR 0003: off, every /admin/integrations* route is a 404.
            'wizard.enabled' => RequireWizardEnabled::class,
        ]);

    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // One error shape for the whole API: RFC 7807, with the trace id that
        // the logs and the audit rows carry.
        // A refused operation is a 403 on every surface — as a Problem on the
        // API (below), and as Laravel's own 403 on a screen, not a 500.
        $exceptions->map(NotAllowed::class, fn (NotAllowed $e) => new AccessDeniedHttpException('This caller may not perform that operation.', $e));
        // HUMAN-QUEUE #80 (a): a defensive second form of the same kind —
        // `ProblemRenderer` already recognises the raw `TenantOffboarded`
        // directly and unconditionally, so this mapping is not load-bearing
        // today, but it keeps the two refusals the same shape: a 409, not a
        // bare 500, is what anything downstream of the custom renderer ever
        // sees for this exception.
        $exceptions->map(TenantOffboarded::class, fn (TenantOffboarded $e) => new ConflictHttpException($e->getMessage(), $e));
        $exceptions->render(fn (Throwable $e, Request $request) => ProblemRenderer::render($e, $request));

        // ADR 0014: a connector secret typed into a form never comes back as `old()` input, whatever fails.
        $exceptions->dontFlash(['api_key', 'agent_key']);

        $exceptions->context(fn (): array => ['trace_id' => Problem::traceId()]);

        // A database error, WITHOUT what it was bound to (HUMAN-QUEUE #69). A
        // QueryException's message carries the bound values, and the driver's
        // own message can too ("Key (email)=(…) already exists") — and it
        // arrives wrapped, too: Laravel rethrows a deadlock in a nested
        // transaction as a DeadlockException (a PDOException, not a
        // QueryException) with the same message. So the whole chain is looked
        // at; the template, the SQLSTATE and where it was thrown are enough to
        // find the fault. (The trace carries no arguments —
        // zend.exception_ignore_args.)
        $exceptions->report(function (Throwable $e): ?false {
            $database = SafeReason::databaseCause($e);

            if ($database === null) {
                return null;
            }

            Log::error('A database statement failed.', [
                'exception' => $e::class,
                'sqlstate' => (string) $database->getCode(),
                'connection' => $database instanceof QueryException ? $database->getConnectionName() : null,
                'sql' => $database instanceof QueryException ? $database->getSql() : null,
                'at' => $e->getFile().':'.$e->getLine(),
                // Frames as file:line only — getTraceAsString() prints the
                // arguments whenever zend.exception_ignore_args is off, and
                // an environment that is not our image may have it off.
                'trace' => array_map(
                    fn (array $frame): string => ($frame['file'] ?? '?').':'.($frame['line'] ?? '?'),
                    array_slice($e->getTrace(), 0, 20),
                ),
                'trace_id' => Problem::traceId(),
            ]);

            return false;
        });
    })->create();

<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\E2e\E2eRoutes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * THE END-TO-END LOGIN. Loaded only by E2eRoutes::shouldRegister() — testing
 * environment AND the e2e switch — so in any other deployment this file is
 * never read and the path is a plain 404.
 *
 * It puts a ventSSO-shaped identity in the session, with the role asked for,
 * and the tenant by slug. The subject is `e2e-<role>`: pseudonymous, and
 * obvious in any audit row it leaves. A GET that logs in is login-CSRF by
 * design — acceptable only because the route exists nowhere but a testing
 * environment with the e2e switch, and the browser tests run isolated.
 */
Route::middleware('web')->get('/__e2e/login', function (Request $request) {
    // Checked again at request time: a route cache built under the e2e switch
    // would carry this route anywhere; this line keeps it shut there.
    abort_unless(E2eRoutes::shouldRegister((string) app()->environment(), config('ventpay.e2e.enabled')), 404);

    $role = (string) $request->query('role', 'readonly');
    abort_unless(in_array($role, ['readonly', 'support', 'finance', 'admin', 'owner'], true), 422);

    $tenant = Tenant::query()->where('slug', (string) $request->query('tenant', 'e2e-alfa'))->first();

    // A fresh session, nothing carried over from an earlier login (a tenant
    // from the last run would otherwise stay selected).
    $request->session()->invalidate();
    $request->session()->put(RequireAdminSession::SESSION_KEY, new SsoIdentity('e2e-'.$role, roles: [$role]));
    $request->session()->put(RequireAdminSession::SIGNED_IN_AT, time());

    if ($tenant !== null) {
        $request->session()->put(AdminScope::SESSION_KEY, $tenant->id);
    }

    // Only a path on this site — not `https://…`, not `//host`.
    $to = (string) $request->query('to', '/admin');

    return redirect(str_starts_with($to, '/') && ! str_starts_with($to, '//') ? $to : '/admin');
})->name('e2e.login');

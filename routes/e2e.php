<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * THE END-TO-END LOGIN. Loaded only by E2eRoutes::shouldRegister() — testing
 * environment AND the e2e switch — so in any other deployment this file is
 * never read and the path is a plain 404.
 *
 * It puts a ventSSO-shaped identity in the session, with the role asked for,
 * and the tenant by slug. The subject is `e2e-<role>`: pseudonymous, and
 * obvious in any audit row it leaves.
 */
Route::middleware('web')->get('/__e2e/login', function (Request $request) {
    $role = (string) $request->query('role', 'readonly');
    abort_unless(in_array($role, ['readonly', 'support', 'finance', 'admin', 'owner'], true), 422);

    $tenant = Tenant::query()->where('slug', (string) $request->query('tenant', 'e2e-alfa'))->first();

    $request->session()->regenerate();
    $request->session()->put(RequireAdminSession::SESSION_KEY, new SsoIdentity('e2e-'.$role, roles: [$role]));

    if ($tenant !== null) {
        $request->session()->put(AdminScope::SESSION_KEY, $tenant->id);
    }

    return redirect((string) $request->query('to', '/admin'));
})->name('e2e.login');

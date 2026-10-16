<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\Contracts\WorkspaceMembers;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Which tenant the admin screens are about, for this session.
 *
 * A POST, not a link. Choosing changes what every subsequent screen shows, and
 * a GET that changes state is one a browser, a crawler or a prefetch can
 * trigger without anybody deciding anything.
 *
 * VALIDATED AGAINST THE LIST, not trusted. The id arrives from a form and
 * goes into the session, where every later screen reads it and binds the
 * database to it — so an unvalidated one would let a signed-in administrator
 * name any string and have it bound. The directory is the allow-list.
 */
final class SelectTenantController
{
    public function __invoke(Request $request, AdminScope $scope, WorkspaceMembers $members, TenantContext $tenants): RedirectResponse
    {
        $wanted = (string) $request->input('tenant');

        $known = array_map(fn ($tenant): string => $tenant->id, $scope->selectableTenants());

        if (! in_array($wanted, $known, true)) {
            // Back without a message rather than a 422: the form only ever
            // offers real ids, so arriving here means the request did not come
            // from the form, and it gets nothing to learn from.
            return back();
        }

        $request->session()->put(AdminScope::SESSION_KEY, $wanted);

        // ADR 0006 (2): the person who now looks at this tenant is written to
        // its membership MIRROR (display and audit context — authorization
        // never reads it). Idempotent; an offboarded tenant takes nobody back.
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        if ($identity instanceof SsoIdentity) {
            try {
                $tenants->runFor($wanted, fn () => $members->record($identity), $scope->sessionMode());
            } catch (TenantOffboarded) {
                // Not recorded; the selection itself stands.
            }
        }

        return redirect('/admin');
    }
}

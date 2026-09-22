<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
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
    public function __invoke(Request $request, AdminScope $scope): RedirectResponse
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

        return redirect('/admin');
    }
}

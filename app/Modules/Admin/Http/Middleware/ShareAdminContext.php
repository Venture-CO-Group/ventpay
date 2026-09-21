<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * What every admin screen gets without asking.
 *
 * Kept deliberately small. Shared props travel with EVERY response, including
 * partial reloads, so anything expensive here is paid for on every
 * interaction — and anything sensitive here leaks onto every screen whether it
 * needed it or not.
 */
final class ShareAdminContext extends Middleware
{
    protected $rootView = 'admin';

    /**
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        // FROM THE SESSION, not from the request attribute the route
        // middleware sets. Inertia shares its props before `$next($request)`,
        // and group middleware runs before route middleware — so at this
        // point `RequireAdminSession` has not run and the attribute is not
        // there. Reading the session makes this independent of an ordering
        // that is easy to change and hard to notice having changed.
        $identity = $request->hasSession()
            ? $request->session()->get(RequireAdminSession::SESSION_KEY)
            : null;

        if (! $identity instanceof SsoIdentity) {
            $identity = null;
        }

        return array_merge(parent::share($request), [
            // The subject and a display name — never the token, never the
            // claims. The screen greets a person; it does not carry their
            // credential around.
            'identity' => $identity === null ? null : [
                'subject' => $identity->subject,
                'name' => $identity->name,
                'email' => $identity->email,
            ],
            // The admin's own language, which is NOT the language a document
            // is issued in (specifikáció 20.3). That one follows the customer.
            'locale' => app()->getLocale(),
        ]);
    }
}

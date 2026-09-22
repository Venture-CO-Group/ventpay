<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Identity\Domain\SsoIdentity;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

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
     * Two things the browser must not keep.
     *
     * `no-store`, because the default `no-cache, private` still lets a page
     * carrying revenue figures sit in the back/forward cache and on disk. And
     * `encryptHistory`, because Inertia puts the whole page payload — every
     * figure and the signed-in subject, name and email — into
     * `history.state`, which survives the tab and outlives the session.
     */
    public function handle(Request $request, Closure $next): Response
    {
        Inertia::encryptHistory();

        $response = parent::handle($request, $next);

        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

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
            // The subject, the name and the email — and nothing else. The
            // email IS a claim and IS personal data; it is here because the
            // layout falls back to it when ventSSO sent no display name, and
            // a greeting that says nothing is worse than one that says an
            // address. What never travels is the TOKEN: the screen greets a
            // person, it does not carry their credential around.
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

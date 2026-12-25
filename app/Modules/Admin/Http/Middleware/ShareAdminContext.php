<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Middleware;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\PaletteMenu;
use App\Modules\Admin\Application\Realtime\RealtimeSettings;
use App\Modules\Admin\Domain\AdminRole;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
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
        // Within its absolute lifetime only, the same reading the route
        // middleware makes: past it, no page shares who or which tenants.
        $identity = RequireAdminSession::freshIdentity($request);

        return array_merge(parent::share($request), [
            // The subject, the name and the email — and nothing else. The
            // email IS a claim and IS personal data; it is here because the
            // layout falls back to it when ventSSO sent no display name, and
            // a greeting that says nothing is worse than one that says an
            // address. What never travels is the TOKEN: the screen greets a
            // person, it does not carry their credential around.
            //
            // `isOwner`/`isAdmin` (wizard screens packet, ADR 0003) are the
            // two role facts added here, and only booleans — never the raw
            // role list. The wizard disables the two reserved scopes and the
            // `complete` step for an admin PROACTIVELY, with the reason in
            // words, rather than letting them submit and learn it from a
            // 403: the route itself answers that refusal as Laravel's
            // generic access page, not a bag a screen can read (`NotAllowed`
            // is not among `IntegrationSetupStepsController::attempt()`'s
            // catches, on purpose — the domain owns that rule once, not a
            // route guard repeating it). `isAdmin` is also what hides the
            // wizard's own nav item from a role that would only ever 403 on
            // it (`AdminLayout.vue`) — `admin.session:admin` needs exactly
            // this rank or higher, the same hierarchy `AdminRole` already
            // reads for every per-screen role check.
            'identity' => $identity === null ? null : [
                'subject' => $identity->subject,
                'name' => $identity->name,
                'email' => $identity->email,
                'isOwner' => AdminRole::named('owner')->satisfiedBy($identity),
                'isAdmin' => AdminRole::named('admin')->satisfiedBy($identity),
            ],
            // The admin's own language, which is NOT the language a document
            // is issued in (specifikáció 20.3). That one follows the customer.
            'locale' => app()->getLocale(),
            // ADR 0003 (owner decision, 2026-10-01): OFF, the wizard's own
            // routes already 404 before `admin.session` is even asked
            // (`RequireWizardEnabled`) — this is only so the navigation does
            // not offer a link that leads nowhere. Reading the same switch
            // `LiveSwitches` reads, never a second source of truth for it.
            'wizardEnabled' => Config::get('ventpay.live.wizard') === true,
            // What the top bar shows on every screen: the tenant in view and
            // the ones to switch to, the build and whether money is real.
            // Only for a person with an admin role — a signed-in ventSSO
            // identity WITHOUT one gets the 403 page, and that page must not
            // carry the tenant list (review, PR #119). Slugs, as the selector
            // already shows them; version and mode are what /health says.
            'shell' => $identity !== null && AdminRole::named('readonly')->satisfiedBy($identity)
                ? fn (): array => $this->shell() + [
                    // M7.2: where the bell may open a socket — null while Reverb
                    // is off, and the bell polls.
                    'realtime' => app(RealtimeSettings::class)->forShell($request),
                    // ADR 0010: the palette's "Go to" and "Actions", cut by
                    // role on the server.
                    'palette' => PaletteMenu::for($identity, Config::get('ventpay.live.wizard') === true),
                ]
                : null,
        ]);
    }

    /**
     * @return array{version: string, mode: 'live'|'test', paymentsLive: bool, tenant: array{id: string, slug: string}|null, tenants: list<array{id: string, slug: string, offboarded: bool}>}
     */
    private function shell(): array
    {
        $tenants = app(AdminScope::class)->selectableTenants();
        // The session's tenant, checked against the list already in hand —
        // `sessionTenant()` would read the directory a second time.
        $current = session(AdminScope::SESSION_KEY);
        $tenant = null;

        foreach ($tenants as $candidate) {
            if ($candidate->id === $current) {
                $tenant = ['id' => $candidate->id, 'slug' => $candidate->slug];
            }
        }

        return [
            'version' => (string) Config::get('ventpay.version', 'dev'),
            // The world in view (ADR 0004 §7): the session's choice, live by
            // default once payments are live. `paymentsLive` is the switch
            // itself — /health's reading — so the bar can tell "looking at
            // live" from "real money moves".
            'mode' => app(AdminScope::class)->sessionMode()->value,
            'paymentsLive' => Config::get('ventpay.live.payments') === true,
            'tenant' => $tenant,
            'tenants' => array_map(
                fn ($candidate): array => ['id' => $candidate->id, 'slug' => $candidate->slug, 'offboarded' => $candidate->offboarded],
                $tenants,
            ),
        ];
    }
}

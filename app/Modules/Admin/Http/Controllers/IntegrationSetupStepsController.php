<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\AbandonIntegrationSetupRequest;
use App\Modules\Admin\Http\Requests\ChooseIntegrationScopesRequest;
use App\Modules\Admin\Http\Requests\IntegrationSetupStepRequest;
use App\Modules\Admin\Http\Requests\IntegrationSetupVersionRequest;
use App\Modules\Admin\Http\Requests\RegisterIntegrationClientRequest;
use App\Modules\Admin\Http\Requests\RegisterIntegrationEndpointRequest;
use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Integrations\Domain\AlreadyRevealed;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\InvalidTransition;
use App\Modules\Integrations\Domain\SetupNotFound;
use App\Modules\Integrations\Domain\SetupPrefixTaken;
use App\Modules\Integrations\Domain\VersionConflict;
use Closure;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;

/**
 * Every wizard step but the first (`IntegrationSetupsController::store()`)
 * and the signing-key reveal (`RevealSigningKeyController`, which answers
 * JSON directly rather than a redirect — ADR 0003 "Titkok").
 *
 * Depends on `IntegrationSetups` ONLY — the Integrations module's Domain
 * contract, the one seam a module boundary allows (CLAUDE.md §3): an Admin
 * controller reaching into another module's Application layer is exactly
 * what `ModuleBoundariesTest` refuses — the same shape
 * `DunningOverrideController` already keeps with `Dunning\Domain\Contracts\
 * DunningProcesses`.
 *
 * A refusal comes back to the form in its own error bag, as a code the
 * screen translates — the same shape `DunningOverrideController` already
 * gives its own refusals.
 */
final class IntegrationSetupStepsController
{
    public function __construct(private readonly IntegrationSetups $setups) {}

    public function scopes(string $setup, ChooseIntegrationScopesRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'scopes', fn (string $actor) => $this->setups->chooseScopes(
            $setup,
            $request->expectedVersion(),
            $request->scopes(),
            $request->planAllowList(),
            $actor,
        ));
    }

    public function client(string $setup, RegisterIntegrationClientRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'client', fn (string $actor) => $this->setups->registerClient(
            $setup,
            $request->expectedVersion(),
            $request->clientId(),
            $actor,
        ));
    }

    public function endpoint(string $setup, RegisterIntegrationEndpointRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'endpoint', fn (string $actor) => $this->setups->registerEndpoint(
            $setup,
            $request->expectedVersion(),
            $request->url(),
            $request->eventNames(),
            $request->description(),
            $actor,
        ));
    }

    public function probe(string $setup, IntegrationSetupVersionRequest $request): RedirectResponse
    {
        // `'wizard'`, not `'probe'` (PR #99 review, SHOULD #K): the three
        // steps that carry nothing but `expected_version` share ONE form
        // request, `IntegrationSetupVersionRequest`, whose OWN `$errorBag`
        // is `'wizard'` — a validation failure on its single field
        // (`expected_version` itself missing or not an integer) flashes
        // there regardless of which of the three asked. Naming a different
        // bag here would only ever catch the DOMAIN refusal below, leaving
        // the request's own validation failure in a bag the screen never
        // reads.
        return $this->attempt($request, $setup, 'wizard', fn (string $actor) => $this->setups->runProbe(
            $setup,
            $request->expectedVersion(),
            $actor,
        ));
    }

    public function awaiting(string $setup, IntegrationSetupVersionRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'wizard', fn (string $actor) => $this->setups->markAwaitingVentsso(
            $setup,
            $request->expectedVersion(),
            $actor,
        ));
    }

    public function complete(string $setup, IntegrationSetupVersionRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'wizard', fn (string $actor) => $this->setups->complete(
            $setup,
            $request->expectedVersion(),
            $actor,
        ));
    }

    public function abandon(string $setup, AbandonIntegrationSetupRequest $request): RedirectResponse
    {
        return $this->attempt($request, $setup, 'abandon', fn (string $actor) => $this->setups->abandon(
            $setup,
            $request->expectedVersion(),
            $request->reason(),
            $actor,
        ));
    }

    private function attempt(IntegrationSetupStepRequest $request, string $setupId, string $bag, Closure $write): RedirectResponse
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $back = redirect("/admin/integrations/{$setupId}");

        try {
            $write($identity->name ?? $identity->subject);
        } catch (SetupNotFound) {
            abort(404);
        } catch (InvalidTransition) {
            return $back->withErrors(['wizard' => 'invalid_transition'], $bag);
        } catch (VersionConflict) {
            return $back->withErrors(['wizard' => 'version_conflict'], $bag);
        } catch (AlreadyRevealed) {
            return $back->withErrors(['wizard' => 'already_revealed'], $bag);
        } catch (SetupPrefixTaken|CustomerRefPrefixTaken) {
            return $back->withErrors(['wizard' => 'prefix_taken'], $bag);
        } catch (ServiceClientAlreadyRegistered) {
            return $back->withErrors(['wizard' => 'client_already_registered'], $bag);
        } catch (InvalidArgumentException) {
            return $back->withErrors(['wizard' => 'invalid'], $bag);
        }

        return $back;
    }
}

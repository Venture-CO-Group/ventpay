<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Requests\StartIntegrationSetupRequest;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\PrefixHeldByLiveClient;
use App\Modules\Integrations\Domain\SetupPrefixTaken;
use App\Modules\Platform\Domain\Contracts\Tenants;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The wizard's own list, and starting a new one (ADR 0003 §2 step 1).
 *
 * The screens themselves are the next packet — this renders the Inertia page
 * name with its props, the same shape every other admin screen already does.
 */
final class IntegrationSetupsController
{
    public function index(Request $request, AdminScope $scope, IntegrationSetups $setups, Tenants $tenants): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Integrations', ['tenant' => null, 'setups' => [], 'tenantOffboarded' => false]);
        }

        // The tenant's own zone, read inside the bound scope — the same
        // pattern `DunningProcessController` already follows, so a setup
        // "started" at 23:50 local does not read as the next calendar day.
        [$rows, $tz, $tenantOffboarded] = $scope->forTenant(
            $tenantId,
            fn (): array => [$setups->forTenant(), $tenants->timezone(), $tenants->isOffboarded()],
        );

        return Inertia::render('Integrations', [
            'tenant' => $tenantId,
            'setups' => array_map(fn (IntegrationSetup $setup): array => $this->present($setup, $tz), $rows),
            // HUMAN-QUEUE #80 review (PR #100), SHOULD #3: disables the
            // "start" form, client-side, before the admin's own `X-Inertia`
            // request to the guarded route ever goes out.
            'tenantOffboarded' => $tenantOffboarded,
        ]);
    }

    public function store(StartIntegrationSetupRequest $request, IntegrationSetups $setups): RedirectResponse
    {
        $identity = $request->session()->get(RequireAdminSession::SESSION_KEY);

        abort_unless($identity instanceof SsoIdentity, 403);

        $back = redirect('/admin/integrations');

        try {
            $setup = $setups->start($request->appName(), $request->customerRefPrefix(), $identity->name ?? $identity->subject);
        } catch (SetupPrefixTaken|PrefixHeldByLiveClient) {
            return $back->withErrors(['start' => 'prefix_taken'], 'start');
        } catch (InvalidArgumentException) {
            return $back->withErrors(['start' => 'invalid'], 'start');
        }

        return redirect("/admin/integrations/{$setup->id}");
    }

    /**
     * @return array<string, mixed>
     */
    private function present(IntegrationSetup $setup, string $tz): array
    {
        return [
            'id' => $setup->id,
            'state' => $setup->state->value,
            'appName' => $setup->appName,
            'customerRefPrefix' => $setup->customerRefPrefix,
            'createdAt' => $setup->createdAt->copy()->setTimezone($tz)->toIso8601String(),
        ];
    }
}

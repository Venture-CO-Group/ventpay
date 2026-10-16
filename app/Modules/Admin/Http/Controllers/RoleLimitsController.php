<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Requests\UpdateRoleLimitRequest;
use App\Modules\Platform\Domain\Authorization\RoleLimit;
use App\Modules\Platform\Domain\Contracts\RoleLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Config;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The owner's page for per-role money limits (ADR 0005, UI v2 U9).
 *
 * Whole HUF, as typed: HUF has no minor part, so the figure shown and the
 * figure sent are the same integer. A role with no row shows 0 and says it is
 * not configured — which is what it enforces.
 */
final class RoleLimitsController
{
    public function show(AdminScope $scope, RoleLimits $limits): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $all = $scope->forTenant($tenantId, fn (): array => $limits->all());

        return Inertia::render('RoleLimits', [
            'tenant' => $tenantId,
            'currency' => RoleLimit::CURRENCY,
            'defaultPerTransactionMinor' => RoleLimit::DEFAULT_PER_TRANSACTION_MINOR,
            'defaultDailyMinor' => RoleLimit::DEFAULT_DAILY_MINOR,
            'thresholdMinor' => (int) Config::get('ventpay.identity.step_up.threshold_minor'),
            'limits' => array_map(fn (RoleLimit $l): array => [
                'role' => $l->role,
                'perTransactionMinor' => $l->perTransactionMinor,
                'dailyMinor' => $l->dailyMinor,
                'configured' => $l->configured,
            ], $all),
        ]);
    }

    public function update(string $role, UpdateRoleLimitRequest $request, RoleLimits $limits): RedirectResponse
    {
        try {
            $limits->set($role, $request->perTransactionMinor(), $request->dailyMinor());
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return redirect('/admin/settings/role-limits')->with('limitsSaved', $role);
    }
}

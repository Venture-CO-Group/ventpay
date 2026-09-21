<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every tenant at once — the only screen that does that.
 *
 * THE OWNER ASKED FOR BOTH VIEWS, SAFELY (2026-09-21), and "safely" is the
 * whole shape of this. The obvious way to aggregate across tenants is to give
 * the reader a database role that bypasses row level security and write one
 * query. That is one forgotten `where` clause away from showing a customer
 * somebody else's revenue, and nothing would fail first.
 *
 * SO IT BINDS EACH TENANT IN TURN AND ADDS UP AFTERWARDS. Row level security
 * applies, forced, to every read — the same protection the API has. A bug
 * here counts a tenant twice or misses one; it cannot cross them.
 *
 * `owner` ONLY, at the route. This is the single place in the system where
 * more than one customer's figures are in front of one person, and the role
 * that sees it is the one that already owns all of them.
 *
 * WHAT IT DELIBERATELY DOES NOT SHOW is any tenant's name beside any tenant's
 * number. The question this screen answers is "how is the platform doing",
 * and a per-tenant breakdown answers a different one — which the tenant view
 * already answers, one tenant at a time, behind a milder role.
 */
final class PlatformDashboardController
{
    public function __invoke(AdminScope $scope, RevenueReport $revenue): Response
    {
        $now = Date::now();

        $perTenant = $scope->acrossTenants(
            fn (): array => [
                'monthly' => $revenue->asOf($now)->monthlyHuf,
                'annual' => $revenue->asOf($now)->annualHuf,
            ],
        );

        // THE SUM IS MONEY ARITHMETIC, and it is done in the Money value
        // object rather than on integers — same currency, same exponent,
        // checked by the type. The first prohibition applies here as much as
        // anywhere: there is no float in this, and no minor unit added by
        // hand.
        $huf = app('App\Modules\Platform\Domain\Contracts\Currencies')->get('HUF');
        $monthly = Money::of(0, $huf);
        $annual = Money::of(0, $huf);

        foreach ($perTenant as $figures) {
            $monthly = $monthly->plus($figures['monthly']);
            $annual = $annual->plus($figures['annual']);
        }

        return Inertia::render('PlatformDashboard', [
            'tenantCount' => count($perTenant),
            'monthly' => ['formatted' => $monthly->formatted(), 'minor' => $monthly->amountMinor],
            'annual' => ['formatted' => $annual->formatted(), 'minor' => $annual->amountMinor],
            'asOf' => $now->toIso8601String(),
        ]);
    }
}

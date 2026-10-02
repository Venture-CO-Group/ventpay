<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\UnreportableCharge;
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
    public function __construct(private readonly Currencies $currencies) {}

    public function __invoke(AdminScope $scope, RevenueReport $revenue): Response
    {
        $now = Date::now();

        $failed = [];

        $perTenant = $scope->acrossTenants(function (string $tenantId) use ($revenue, $now, &$failed): ?array {
            try {
                // ONCE per tenant, not once per figure. The first version
                // called `asOf()` twice — two full reporting passes for the
                // same moment — while the class beside it described the cost
                // as "one pass per tenant". Now that sentence is true.
                $snapshot = $revenue->asOf($now);

                return ['monthly' => $snapshot->monthlyHuf, 'annual' => $snapshot->annualHuf];
            } catch (UnreportableCharge $e) {
                // ONE TENANT'S BAD ROW DOES NOT TAKE THE SCREEN. A single
                // subscription with an interval the report cannot read would
                // otherwise blank the owner's whole platform view — and not
                // say which tenant caused it. Named instead, the way the
                // snapshot already names currencies it could not convert:
                // an incomplete total that says what is missing beats a
                // screen that shows nothing.
                $failed[] = $tenantId;

                return null;
            }
        });

        // THE SUM IS MONEY ARITHMETIC, and it is done in the Money value
        // object rather than on integers — same currency, same exponent,
        // checked by the type. The first prohibition applies here as much as
        // anywhere: there is no float in this, and no minor unit added by
        // hand.
        $huf = $this->currencies->get('HUF');
        $monthly = Money::of(0, $huf);
        $annual = Money::of(0, $huf);

        foreach ($perTenant as $figures) {
            if ($figures === null) {
                continue;
            }

            $monthly = $monthly->plus($figures['monthly']);
            $annual = $annual->plus($figures['annual']);
        }

        return Inertia::render('PlatformDashboard', [
            'tenantCount' => count($perTenant),
            // Said out loud, not swallowed. A total that quietly omits a
            // tenant is worse than one that names the omission.
            'unreadable' => $failed,
            'monthly' => ['formatted' => $monthly->displayIn(MoneyDisplay::requestLocale()), 'minor' => $monthly->amountMinor],
            'annual' => ['formatted' => $annual->displayIn(MoneyDisplay::requestLocale()), 'minor' => $annual->amountMinor],
            'asOf' => $now->toIso8601String(),
        ]);
    }
}

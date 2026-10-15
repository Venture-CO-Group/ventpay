<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\DashboardFigures;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Reporting\Domain\Contracts\MrrMovementReport;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\Contracts\RevenueTrendReport;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The first screen (specifikáció 20.1): what the business is running at.
 *
 * EVERY AMOUNT ARRIVES FORMATTED, and that is a rule rather than a
 * convenience (CLAUDE.md §11). A front end that formats money has to know
 * each currency's exponent, and the moment it knows that it can also be wrong
 * about it — HUF with two decimals is a hundredfold error displayed to the
 * person whose job is to notice hundredfold errors. So `MoneyDisplay` (the
 * same formatter the `/v1` `display` field uses, HUMAN-QUEUE #98) does it
 * once, on the side that owns the currency registry, grouped and localized
 * for the admin's own request language, and the screen renders a string it
 * cannot misinterpret.
 *
 * THE MINOR UNITS TRAVEL TOO, and not for arithmetic: a chart needs a number
 * to scale a bar by. They are integers, named so nobody mistakes them for
 * something to add up, and nothing in the client ever does.
 *
 * WHAT THIS DOES NOT DO is decide anything. Every figure comes from the
 * Reporting module's read-only contracts, which is also why the dashboard can
 * say "provisional" honestly: that flag is the ledger's own statement about
 * itself, not a guess made here.
 *
 * AND IT IS ABOUT ONE TENANT. Everything the Reporting module reads is behind
 * row level security, which answers with nothing at all when no tenant is
 * bound — so without this the screen would have shown 0 Ft and 0 subscriptions
 * on every deployment, to the person whose job is to notice when something is
 * zero. The second reviewer measured exactly that. With no tenant chosen it
 * says so and offers the list instead of rendering a confident nothing.
 */
final class DashboardController
{
    public function __invoke(
        Request $request,
        AdminScope $scope,
        RevenueReport $revenue,
        SubscriptionsReport $subscriptions,
        MrrMovementReport $movement,
        RevenueTrendReport $trend,
        DashboardFigures $figures,
    ): Response {
        // Re-checked on read: see `AdminScope::sessionTenant()`.
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            $selectable = $scope->selectableTenants();

            // NOT ZEROES. A dashboard that renders an empty business because
            // nobody told it whose business to render is the failure this
            // whole screen exists to catch, performed by the screen itself.
            return Inertia::render('Dashboard', [
                'tenant' => null,
                // A SLUG, not a display name: `TenantSummary` carries the
                // id, the slug, the timezone and the offboarded flag, and the
                // slug is the handle a person operating this system already
                // knows a tenant by. `offboarded` marks a kivezetett bérlő
                // (HUMAN-QUEUE #80 a) — the selector still offers it, read-only
                // screens still work on it, only the money-moving writes
                // refuse (`admin.tenant.active`).
                'tenants' => array_map(
                    fn ($tenant): array => ['id' => $tenant->id, 'slug' => $tenant->slug, 'offboarded' => $tenant->offboarded],
                    $selectable,
                ),
            ]);
        }

        return $scope->forTenant(
            $tenantId,
            fn (): Response => $this->render(
                $tenantId,
                $request->attributes->get('admin_identity'),
                $revenue,
                $subscriptions,
                $movement,
                $trend,
                $figures,
            ),
        );
    }

    private function render(
        string $tenantId,
        mixed $identity,
        RevenueReport $revenue,
        SubscriptionsReport $subscriptions,
        MrrMovementReport $movement,
        RevenueTrendReport $trend,
        DashboardFigures $figures,
    ): Response {
        $now = Date::now();

        $run = $revenue->asOf($now);
        // THIRTY DAYS BACK, because movement needs a window and the snapshot
        // reports its own. Not configurable yet: a dashboard whose period is
        // adjustable before anybody has used it once is a setting nobody
        // asked for.
        $windowStart = $now->copy()->subDays(30);
        $subs = $subscriptions->between($windowStart, $now);
        $moved = $movement->between($windowStart, $now);
        $revenueTrend = $trend->daily($now, 30);
        $netPercent = $moved->netPercent($run->monthlyHuf);
        $net = $moved->net();

        return Inertia::render('Dashboard', [
            'tenant' => $tenantId,
            'revenue' => [
                'asOf' => $run->asOf,
                'monthly' => $this->money($run->monthlyHuf),
                'annual' => $this->money($run->annualHuf),
                'byCurrency' => $this->amounts($run->monthly),
                'atRisk' => $this->amounts($run->atRisk),
                'ending' => $this->amounts($run->ending),
                // Said out loud on the screen rather than left out of it: a
                // currency with no usable quotation is missing from the forint
                // total, and a total that quietly omits part of the business
                // is worse than one that says what it left out.
                'unconvertible' => $run->unconvertible,
                'fxQuoteDate' => $run->fxQuoteDate,
                'fxStale' => $run->fxStale,
            ],
            // THE HERO (U4): run rate, its 30-day movement, and the booked
            // revenue line. The delta is the movement report's own statement;
            // a window with no run rate to move from has no percentage, and
            // says so with a null rather than an invented zero.
            'hero' => [
                'mrr' => $this->money($run->monthlyHuf)['formatted'],
                'annual' => $this->money($run->annualHuf)['formatted'],
                'delta' => $netPercent === null ? null : [
                    'direction' => $net->isPositive() ? 'up' : ($net->isNegative() ? 'down' : 'flat'),
                    'display' => $netPercent.'%',
                    'amount' => $this->money($net)['formatted'],
                ],
                'revenue' => [
                    'total' => $this->money($revenueTrend->total)['formatted'],
                    'days' => $revenueTrend->days,
                    'points' => $revenueTrend->points,
                ],
            ],
            'currencies' => $figures->currencyCards($run, $now),
            // Only what the lifecycle data can honestly say: new and churn.
            // Expansion and contraction need amount history nothing records.
            'movement' => [
                'windowStart' => $moved->windowStart,
                'windowEnd' => $moved->windowEnd,
                'new' => $this->money($moved->new),
                'churn' => $this->money($moved->churn),
                'net' => $this->money($net),
                'unconvertible' => $moved->unconvertible,
                'fxStale' => $moved->fxStale,
            ],
            'dunning' => $figures->dunning($windowStart, $now),
            'fx' => $figures->fxAlerts($run, $now),
            'quickActions' => $identity instanceof SsoIdentity ? $figures->quickActions($identity) : [],
            'subscriptions' => [
                'byState' => $subs->countsByState,
                'total' => array_sum($subs->countsByState),
                // The two parts, not a ratio. A churn rate that doubles
                // because the denominator fell is a different business event
                // from one that doubles because customers left — the
                // snapshot's own docblock says so, and the screen keeps them
                // apart for the same reason.
                'started' => $subs->started,
                'ended' => $subs->ended,
                'windowStart' => $subs->windowStart,
                'windowEnd' => $subs->windowEnd,
            ],
            // The sixth chapter's switches, read and never written from here.
            // The dashboard is where somebody notices that invoicing has been
            // off for a week.
            'switches' => [
                'payments' => (bool) Config::get('ventpay.live.payments'),
                'invoicing' => (bool) Config::get('ventpay.live.invoicing'),
                'fx' => (bool) Config::get('ventpay.live.fx'),
                'ledgerAuthoritative' => (bool) Config::get('ventpay.live.ledger_authoritative'),
            ],
            // `LEDGER_AUTHORITATIVE=false` means these figures are derived and
            // not the book of record. The screen has to carry that, because a
            // number presented without it gets quoted in a board meeting.
            'provisional' => ! Config::get('ventpay.live.ledger_authoritative'),
        ]);
    }

    /**
     * @param  array<string, Money>  $amounts
     * @return array<string, array{formatted: string, minor: int, currency: string}>
     */
    private function amounts(array $amounts): array
    {
        return array_map(fn (Money $money): array => $this->money($money), $amounts);
    }

    /**
     * @return array{formatted: string, minor: int, currency: string}
     */
    private function money(Money $money): array
    {
        return [
            // Localized (HUMAN-QUEUE #98), in the admin's own request
            // language — `Money::formatted()` is for logs and fixtures, not
            // a screen.
            'formatted' => $money->displayIn(MoneyDisplay::requestLocale()),
            // For scaling a bar, never for adding up. An integer, so a client
            // that tried would at least not do it in floating point.
            'minor' => $money->amountMinor,
            'currency' => $money->currency->code,
        ];
    }
}

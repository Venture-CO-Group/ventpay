<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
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
 * person whose job is to notice hundredfold errors. So `Money::formatted()`
 * does it once, on the side that owns the currency registry, and the screen
 * renders a string it cannot misinterpret.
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
        AdminScope $scope,
        RevenueReport $revenue,
        SubscriptionsReport $subscriptions,
    ): Response {
        $tenantId = session(AdminScope::SESSION_KEY);

        $selectable = $scope->selectableTenants();

        // RE-CHECKED ON READ, not only on write. The selector validates
        // against the list when it stores the id — but a tenant can be
        // deleted or suspended while a session is open, and the session would
        // carry the id on. Row level security then answers with nothing, and
        // the screen renders exactly the confident zero this whole class
        // exists to stop, only now with a tenant id beside it.
        $known = array_map(fn ($tenant): string => $tenant->id, $selectable);

        if (! is_string($tenantId) || ! in_array($tenantId, $known, true)) {
            // NOT ZEROES. A dashboard that renders an empty business because
            // nobody told it whose business to render is the failure this
            // whole screen exists to catch, performed by the screen itself.
            return Inertia::render('Dashboard', [
                'tenant' => null,
                // A SLUG, not a display name: `TenantSummary` carries the
                // id, the slug and the timezone, and the slug is the handle a
                // person operating this system already knows a tenant by.
                'tenants' => array_map(
                    fn ($tenant): array => ['id' => $tenant->id, 'slug' => $tenant->slug],
                    $selectable,
                ),
            ]);
        }

        return $scope->forTenant(
            $tenantId,
            fn (): Response => $this->render($tenantId, $revenue, $subscriptions),
        );
    }

    private function render(
        string $tenantId,
        RevenueReport $revenue,
        SubscriptionsReport $subscriptions,
    ): Response {
        $now = Date::now();

        $run = $revenue->asOf($now);
        // THIRTY DAYS BACK, because movement needs a window and the snapshot
        // reports its own. Not configurable yet: a dashboard whose period is
        // adjustable before anybody has used it once is a setting nobody
        // asked for.
        $subs = $subscriptions->between($now->copy()->subDays(30), $now);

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
            'formatted' => $money->formatted(),
            // For scaling a bar, never for adding up. An integer, so a client
            // that tried would at least not do it in floating point.
            'minor' => $money->amountMinor,
            'currency' => $money->currency->code,
        ];
    }
}

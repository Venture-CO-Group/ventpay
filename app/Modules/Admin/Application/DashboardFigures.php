<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\AdminRole;
use App\Modules\Dunning\Domain\Contracts\DunningFunnelQuery;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\Contracts\FxRateWatch;
use App\Modules\Fx\Domain\FxRateTooOld;
use App\Modules\Fx\Domain\FxWatch;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Reporting\Domain\RevenueSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * The dashboard's derived parts — currency cards, the FX alert, the dunning
 * funnel, the quick actions — so the controller stays the glue it is.
 *
 * Nothing here calculates money. Conversion is `Fx`'s, percentages are the
 * domain value objects', and what leaves is a string or a count.
 */
final readonly class DashboardFigures
{
    /**
     * Only pages that exist, and only for roles that can open them: a tile
     * that leads to a 403 is worse than no tile. `route` names are resolved
     * by the controller, so a renamed route fails a test, not a click.
     *
     * @var array<string, array{route: string, role: string}>
     */
    private const ACTIONS = [
        'subscriptions' => ['route' => 'admin.subscriptions', 'role' => 'readonly'],
        'customers' => ['route' => 'admin.customers', 'role' => 'support'],
        'payments' => ['route' => 'admin.payments', 'role' => 'finance'],
        'documents' => ['route' => 'admin.documents', 'role' => 'finance'],
        'dunning' => ['route' => 'admin.dunning', 'role' => 'finance'],
        'coupons' => ['route' => 'admin.catalog.coupons', 'role' => 'finance'],
        'ledger' => ['route' => 'admin.ledger', 'role' => 'finance'],
    ];

    public function __construct(
        private Fx $fx,
        private FxRateWatch $watch,
        private Currencies $currencies,
        private DunningFunnelQuery $funnel,
    ) {}

    /**
     * @return list<array{id: string, href: string}>
     */
    public function quickActions(SsoIdentity $identity): array
    {
        $actions = [];

        foreach (self::ACTIONS as $id => $action) {
            if (AdminRole::named($action['role'])->satisfiedBy($identity)) {
                $actions[] = ['id' => $id, 'href' => route($action['route'], [], false)];
            }
        }

        return $actions;
    }

    /**
     * One card per currency in the run rate. `stale` is the cut-off
     * `RateTableFx` itself refuses to convert past; a card past it has no
     * forint equivalent (the conversion would be refused) and says so.
     *
     * @return list<array<string, mixed>>
     */
    public function currencyCards(RevenueSnapshot $run, Carbon $now): array
    {
        $huf = $this->currencies->get('HUF');
        $on = $now->toDateString();
        $cards = [];

        foreach ($run->monthly as $code => $monthly) {
            $code = (string) $code;
            $watch = $code === 'HUF' ? null : $this->watch->watch($code, $on);

            $equivalent = null;
            $stale = false;

            if ($code !== 'HUF') {
                try {
                    $equivalent = '≈ '.$this->fx->convert($monthly, $huf, $on)->amount->displayIn(MoneyDisplay::requestLocale());
                } catch (FxRateTooOld|UnknownFxCurrency) {
                    // Named, not hidden: the card says the rate is too old.
                    $stale = true;
                }

                $stale = $stale || ($watch?->isStale($on, $this->maxStaleDays()) ?? false);
            }

            $cards[] = [
                'currency' => $code,
                'amount' => $this->display($monthly),
                'atRisk' => $this->display($run->atRiskIn($code)),
                'ending' => $this->display($run->endingIn($code)),
                'hufEquivalent' => $equivalent,
                'quoteDate' => $watch?->quoteDate,
                'stale' => $stale,
            ];
        }

        return $cards;
    }

    /**
     * What is wrong with the quotations behind the forint figures: older
     * than `fx.max_stale_days`, or moved further in a day than
     * `fx.alert_step_basis_points` (not the quotation guard
     * `fx.max_step_percent`, which refuses a rate; this only warns). Looked at for every foreign currency in the run
     * rate — a currency nobody is billed in cannot hurt a figure.
     *
     * @return array{maxStaleDays: int, stepPercent: string, alerts: list<array<string, mixed>>}
     */
    public function fxAlerts(RevenueSnapshot $run, Carbon $now): array
    {
        $on = $now->toDateString();
        $maxStale = $this->maxStaleDays();
        $step = $this->stepBasisPoints();
        $alerts = [];

        foreach (array_keys($run->monthly) as $code) {
            $code = (string) $code;

            if ($code === 'HUF') {
                continue;
            }

            $watch = $this->watch->watch($code, $on);

            if (! $watch instanceof FxWatch) {
                // Never quoted at all is the stalest there is.
                $alerts[] = ['type' => 'stale', 'currency' => $code, 'quoteDate' => null, 'ageDays' => null, 'movePercent' => null];

                continue;
            }

            if ($watch->isStale($on, $maxStale)) {
                $alerts[] = ['type' => 'stale', 'currency' => $code, 'quoteDate' => $watch->quoteDate, 'ageDays' => $watch->ageDays($on), 'movePercent' => null];
            }

            if ($watch->movesBeyondBasisPoints($step)) {
                $alerts[] = ['type' => 'move', 'currency' => $code, 'quoteDate' => $watch->quoteDate, 'ageDays' => null, 'movePercent' => $watch->movePercent()];
            }
        }

        return ['maxStaleDays' => $maxStale, 'stepPercent' => $this->basisPointsAsPercent($step), 'alerts' => $alerts];
    }

    /**
     * @return array{stages: list<array{key: string, count: int}>, recoveryPercent: int|null}
     */
    public function dunning(Carbon $from, Carbon $to): array
    {
        $funnel = $this->funnel->between($from, $to);

        return [
            'stages' => [
                ['key' => 'entered', 'count' => $funnel->entered],
                ['key' => 'retried', 'count' => $funnel->retried],
                ['key' => 'recovered', 'count' => $funnel->recovered],
                ['key' => 'inProgress', 'count' => $funnel->inProgress],
                ['key' => 'exhausted', 'count' => $funnel->exhausted],
            ],
            'recoveryPercent' => $funnel->recoveryPercent(),
        ];
    }

    private function display(Money $money): string
    {
        return $money->displayIn(MoneyDisplay::requestLocale());
    }

    private function maxStaleDays(): int
    {
        return (int) Config::get('ventpay.fx.max_stale_days');
    }

    private function stepBasisPoints(): int
    {
        return max(1, (int) Config::get('ventpay.fx.alert_step_basis_points', 150));
    }

    /** 150 -> "1.5", 1000 -> "10", 125 -> "1.25": integer arithmetic, no float. */
    private function basisPointsAsPercent(int $basisPoints): string
    {
        $fraction = rtrim(sprintf('%02d', $basisPoints % 100), '0');

        return intdiv($basisPoints, 100).($fraction === '' ? '' : '.'.$fraction);
    }
}

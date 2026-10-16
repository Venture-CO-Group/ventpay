<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\AdminSavedView;
use App\Modules\Admin\Domain\Contracts\AdminSavedViews;
use App\Modules\Admin\Domain\ListCriteria;
use App\Modules\Platform\Domain\Money\MoneyDisplay;

/**
 * The props every filterable list shares beside its rows (UI v2 U5): the
 * filters as the URL holds them, this administrator's saved views and which
 * of them is the current question, and the drawer.
 *
 * THE DRAWER IS A LAZY PROP. Inertia evaluates a closure only when the
 * response includes it — a full visit, or a partial reload asking for
 * `drawer` — so opening a row is one small request, and a list with no
 * `?open=` pays nothing. The closure re-enters the tenant scope itself,
 * because by the time Inertia calls it the controller's scope has closed.
 */
final readonly class ListPageExtras
{
    public function __construct(
        private AdminSavedViews $views,
        private ListDrawer $drawer,
        private AdminScope $scope,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(ListCriteria $criteria, string $tenantId, string $subject): array
    {
        $views = $this->scope->forTenant($tenantId, fn (): array => $this->views->forAdmin($subject, $criteria->kind));
        $params = $criteria->params();
        $active = null;

        foreach ($views as $view) {
            if ($view->params === $params) {
                $active = $view->id;
            }
        }

        $locale = MoneyDisplay::requestLocale();

        return [
            'filters' => $params === [] ? (object) [] : $params,
            // Which filters this list understands: the bar offers exactly these.
            'filterFields' => $criteria->kind->filterKeys(),
            'views' => array_map(fn (AdminSavedView $v): array => ['id' => $v->id, 'name' => $v->name, 'params' => $v->params === [] ? (object) [] : $v->params], $views),
            'activeViewId' => $active,
            'open' => $criteria->open,
            'drawer' => fn (): ?array => $criteria->open === null ? null : $this->scope->forTenant(
                $tenantId,
                fn (): ?array => $this->drawer->for($criteria->kind, $criteria->open, $locale),
            ),
        ];
    }

    /**
     * For the "no tenant selected" render, which has nothing to scope.
     *
     * @return array<string, mixed>
     */
    public function none(): array
    {
        return ['filters' => (object) [], 'filterFields' => [], 'views' => [], 'activeViewId' => null, 'open' => null, 'drawer' => null];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Catalog\Domain\Browse\FeatureLimit;
use App\Modules\Catalog\Domain\Browse\PlanVersionView;
use App\Modules\Catalog\Domain\Browse\PriceView;
use App\Modules\Catalog\Domain\Browse\TierView;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One plan, every version newest first, with its prices and features.
 * Amounts leave formatted — localized, per `MoneyDisplay` (HUMAN-QUEUE #98)
 * — never arithmetic the screen could do itself.
 */
final class CataloguePlanController
{
    public function __invoke(string $plan, AdminScope $scope, CatalogueBrowse $catalogue): Response
    {
        $locale = MoneyDisplay::requestLocale();
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $detail = $scope->forTenant($tenantId, fn () => $catalogue->plan($plan));

        abort_if($detail === null, 404);

        $current = $detail->plan->currentVersion;

        return Inertia::render('CataloguePlan', [
            'plan' => CatalogueController::summary($detail->plan),
            'versions' => array_map(fn (PlanVersionView $v): array => [
                'id' => $v->id,
                'version' => $v->version,
                'published' => $v->isPublished(),
                'current' => $v->version === $current,
                // A draft older than the selling version: publishing it would
                // not change what is sold.
                'superseded' => ! $v->isPublished() && $current !== null && $v->version < $current,
                'publishedAt' => $v->publishedAt?->toDateString(),
                'effectiveFrom' => $v->effectiveFrom?->toDateString(),
                'prices' => array_map(fn (PriceView $p): array => [
                    'currency' => $p->currency,
                    'interval' => $p->interval,
                    'intervalCount' => $p->intervalCount,
                    'model' => $p->model->value,
                    'amount' => $p->amount?->displayIn($locale),
                    'packageSize' => $p->packageSize,
                    'meterKey' => $p->meterKey,
                    'tiers' => array_map(fn (TierView $t): array => [
                        'upTo' => $t->upTo,
                        'unitAmount' => $t->unitAmount->displayIn($locale),
                        // Null when there is none, so the screen need not compare money to zero.
                        'flatAmount' => $t->flatAmount->isZero() ? null : $t->flatAmount->displayIn($locale),
                    ], $p->tiers),
                ], $v->prices),
                'features' => array_map(fn (FeatureLimit $f): array => [
                    'key' => $f->key,
                    'limit' => $f->limit,
                ], $v->features),
            ], $detail->versions),
        ]);
    }
}

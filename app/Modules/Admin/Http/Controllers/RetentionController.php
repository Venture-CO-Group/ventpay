<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Catalog\Domain\Browse\CouponView;
use App\Modules\Catalog\Domain\Browse\PlanSummary;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationStatsRow;
use App\Modules\Subscriptions\Domain\Cancellation\SaveOfferView;
use App\Modules\Subscriptions\Domain\Contracts\CancellationStatistics;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Retention (M7.5, ADR 0009): the tenant's save offers and the cancellation
 * statistics, in the session's world.
 *
 * The offer is a coupon of the catalogue for one plan or every plan; the
 * discount it grants goes through the coupon engine. The statistics are
 * counts — reason codes, offers shown and taken — and never the customer's
 * own words. Every figure leaves formatted: the screen does no arithmetic,
 * not even the acceptance rate.
 */
final class RetentionController
{
    /** How far back the statistics look. */
    private const MONTHS = 12;

    public function show(AdminScope $scope, SaveOffers $offers, CancellationStatistics $statistics, CatalogueBrowse $catalogue): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Retention', ['tenant' => null, 'offers' => [], 'coupons' => [], 'plans' => [], 'reasons' => [], 'months' => []]);
        }

        [$all, $stats, $coupons, $plans] = $scope->forTenant($tenantId, fn (): array => [
            $offers->all(),
            $statistics->since(Carbon::now()->startOfMonth()->subMonths(self::MONTHS - 1)),
            $catalogue->coupons(null, 100)->coupons,
            $catalogue->plans(null, 100)->plans,
        ]);

        $locale = MoneyDisplay::requestLocale();
        $couponCodes = [];

        foreach ($coupons as $coupon) {
            $couponCodes[$coupon->id] = $coupon->code;
        }

        $planNames = [];

        foreach ($plans as $plan) {
            $planNames[$plan->id] = $plan->name;
        }

        return Inertia::render('Retention', [
            'tenant' => $tenantId,
            'offers' => array_map(fn (SaveOfferView $o): array => [
                'id' => $o->id,
                'coupon' => $couponCodes[$o->couponId] ?? null,
                'plan' => $o->planId === null ? null : ($planNames[$o->planId] ?? null),
                'active' => $o->active,
                'createdAt' => Carbon::instance($o->createdAt)->toDateString(),
            ], $all),
            // Only a live coupon can be offered.
            'coupons' => array_values(array_map(fn (CouponView $c): array => [
                'id' => $c->id,
                'code' => $c->code,
                'discount' => $c->percentage?->formatted() ?? $c->amount?->displayIn($locale),
            ], array_filter($coupons, fn (CouponView $c): bool => $c->active))),
            'plans' => array_map(fn (PlanSummary $p): array => ['id' => $p->id, 'name' => $p->name], $plans),
            'reasons' => array_map(
                fn (string $code, int $count): array => ['code' => $code, 'count' => $count],
                array_keys($stats->byReason),
                array_values($stats->byReason),
            ),
            'months' => array_map(fn (CancellationStatsRow $r): array => [
                'month' => $r->month,
                'plan' => $planNames[$r->planId] ?? null,
                'cancelled' => $r->cancelled,
                'offered' => $r->offered,
                'accepted' => $r->accepted,
                'abandoned' => $r->abandoned,
                'acceptedViaApi' => $r->acceptedViaApi,
                'acceptanceRate' => $this->rate($r->accepted, $r->offered),
            ], $stats->rows),
        ]);
    }

    public function store(Request $request, SaveOffers $offers): RedirectResponse
    {
        $validated = $request->validateWithBag('retention', [
            'coupon_id' => ['required', 'string', 'uuid'],
            'plan_id' => ['sometimes', 'nullable', 'string', 'uuid'],
        ]);

        try {
            $offers->create($validated['coupon_id'], $validated['plan_id'] ?? null);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['coupon_id' => __('validation.exists', ['attribute' => 'coupon'])])->errorBag('retention');
        }

        return redirect('/admin/retention');
    }

    public function deactivate(string $offer, SaveOffers $offers): RedirectResponse
    {
        $offers->deactivate($offer);

        return redirect('/admin/retention');
    }

    /** "25%" — exact basis points by integer division, the one rounding (down); a dash when nothing was offered. */
    private function rate(int $accepted, int $offered): ?string
    {
        return $offered === 0 ? null : Percentage::ofBasisPoints(intdiv($accepted * 10_000, $offered))->formatted();
    }
}

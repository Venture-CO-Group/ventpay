<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;

final class CouponController
{
    public function __construct(
        private readonly Coupons $coupons,
        private readonly Currencies $currencies,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            'duration' => ['required', Rule::enum(CouponDuration::class)],
            'duration_in_periods' => ['required_if:duration,repeating', 'nullable', 'integer', 'min:1'],
            // Basis points on the wire too: 20 percent is 2000, never 0.2.
            'percent_bp' => ['required_without:amount_minor', 'nullable', 'integer', 'min:1', 'max:10000'],
            'amount_minor' => ['required_without:percent_bp', 'nullable', 'integer', 'min:1', 'max:1000000000000000'],
            'currency' => ['required_with:amount_minor', 'nullable', 'string', 'size:3'],
            'redeem_by' => ['sometimes', 'nullable', 'date'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'stackable' => ['sometimes', 'boolean'],
            // exists() runs under row level security, so another tenant's
            // plan id fails validation rather than reaching a foreign key —
            // where the difference between 201 and a constraint violation
            // would have answered whether that plan exists.
            'plan_id' => ['sometimes', 'nullable', 'uuid', Rule::exists('plans', 'id')],
        ]);

        $id = $this->coupons->create(
            code: $validated['code'],
            duration: CouponDuration::from($validated['duration']),
            // isset() already excludes null — the rule allows the field to be
            // absent or null, and both mean "not this kind of coupon".
            percentage: isset($validated['percent_bp'])
                ? Percentage::ofBasisPoints((int) $validated['percent_bp'])
                : null,
            amount: isset($validated['amount_minor'])
                ? Money::of(
                    (int) $validated['amount_minor'],
                    $this->currencies->get(strtoupper((string) $validated['currency']))
                )
                : null,
            durationInPeriods: isset($validated['duration_in_periods']) ? (int) $validated['duration_in_periods'] : null,
            redeemBy: isset($validated['redeem_by']) ? Date::parse((string) $validated['redeem_by']) : null,
            maxRedemptions: isset($validated['max_redemptions']) ? (int) $validated['max_redemptions'] : null,
            stackable: (bool) ($validated['stackable'] ?? false),
            planId: $validated['plan_id'] ?? null,
        );

        return response()->json(['data' => ['id' => $id, 'code' => $validated['code']]], 201);
    }
}

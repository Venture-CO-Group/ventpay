<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Catalog\Domain\PlanRef;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The coupon wizard (UI v2, U7): the discount, how long it lasts and its
 * limits, then the code. One write at the end — the `Coupons` contract's own
 * `create` — and a validation endpoint the first steps call, so a step is
 * checked by the same rules the write uses and nothing is stored before the
 * last one.
 *
 * A percentage arrives as decimal text ("12.5") and an amount likewise; both
 * are parsed here, to basis points and to minor units. The screen does not
 * turn text into a number.
 */
final class CouponWizardController
{
    public function __construct(
        private readonly Coupons $coupons,
        private readonly Currencies $currencies,
        private readonly CatalogueBrowse $browse,
        private readonly AdminScope $scope,
    ) {}

    public function create(): Response
    {
        $tenantId = $this->scope->sessionTenant();

        // The plans a coupon may be limited to: one page is enough to pick
        // from, and the rest is reached by typing the plan in the catalogue.
        $plans = $tenantId === null ? [] : $this->scope->forTenant($tenantId, fn () => $this->browse->plans(null, 100)->plans);

        return Inertia::render('CouponWizard', [
            'currencies' => array_values(array_map(fn (Currency $c): array => ['code' => $c->code, 'exponent' => $c->exponent], $this->currencies->all())),
            'durations' => array_map(fn (CouponDuration $d): string => $d->value, CouponDuration::cases()),
            'plans' => array_map(fn ($p): array => [
                'id' => $p->id,
                'label' => $p->productKey.' / '.$p->planKey,
            ], $plans),
        ]);
    }

    /** One step's rules, nothing written. */
    public function validateStep(Request $request): RedirectResponse
    {
        $step = $request->input('step');

        abort_unless(is_string($step) && in_array($step, ['discount', 'terms', 'review'], true), 422);

        $request->validateWithBag('coupon', $this->rules($request, $step));

        return back();
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('coupon', $this->rules($request, 'all'));

        $percentage = null;
        $amount = null;

        if ($data['kind'] === 'percent') {
            $percentage = Percentage::ofBasisPoints((int) DecimalAmount::toBasisPoints($data['percent']));
        } else {
            $currency = $this->currencies->get(strtoupper($data['currency']));
            $amount = Money::of((int) DecimalAmount::toMinor($data['amount'], $currency), $currency);
        }

        try {
            $this->coupons->create(
                code: $data['code'],
                duration: CouponDuration::from($data['duration']),
                percentage: $percentage,
                amount: $amount,
                durationInPeriods: $data['duration'] === 'repeating' ? (int) $data['duration_in_periods'] : null,
                redeemBy: isset($data['redeem_by']) ? Date::parse((string) $data['redeem_by']) : null,
                maxRedemptions: isset($data['max_redemptions']) ? (int) $data['max_redemptions'] : null,
                stackable: (bool) ($data['stackable'] ?? false),
                planId: $data['plan_id'] ?? null,
            );
        } catch (DuplicateCatalogEntry) {
            return back()->withErrors(['wizard' => 'duplicate'], 'coupon');
        } catch (InvalidArgumentException) {
            return back()->withErrors(['wizard' => 'invalid'], 'coupon');
        }

        return redirect('/admin/catalog/coupons');
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(Request $request, string $step): array
    {
        $currency = $this->currencyOf($request->input('currency'));

        $all = [
            'discount' => [
                'kind' => ['required', Rule::in(['percent', 'amount'])],
                'percent' => ['required_if:kind,percent', 'nullable', 'string', function (string $a, mixed $v, Closure $fail): void {
                    $bp = $v === null || $v === '' ? null : DecimalAmount::toBasisPoints($v);

                    if ($v !== null && $v !== '' && ($bp === null || $bp < 1)) {
                        $fail('invalid_percent');
                    }
                }],
                'amount' => ['required_if:kind,amount', 'nullable', 'string', function (string $a, mixed $v, Closure $fail) use ($currency): void {
                    if ($v === null || $v === '' || $currency === null) {
                        return;
                    }

                    $minor = DecimalAmount::toMinor($v, $currency);

                    if ($minor === null || $minor < 1) {
                        $fail('invalid_amount');
                    }
                }],
                'currency' => ['required_if:kind,amount', 'nullable', 'string', 'size:3', fn (string $a, mixed $v, Closure $fail) => $v !== null && $currency === null ? $fail('unknown_currency') : null],
            ],
            'terms' => [
                'duration' => ['required', Rule::enum(CouponDuration::class)],
                'duration_in_periods' => ['required_if:duration,repeating', 'nullable', 'integer', 'min:1', 'max:1200'],
                'redeem_by' => ['nullable', 'date', 'after:today'],
                'max_redemptions' => ['nullable', 'integer', 'min:1'],
                'stackable' => ['sometimes', 'boolean'],
                // exists() runs under row level security: another tenant's
                // plan fails validation like an unknown one.
                'plan_id' => ['nullable', 'uuid', Rule::exists('plans', 'id')],
            ],
            'review' => [
                'code' => ['required', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/'],
            ],
        ];

        return $step === 'all' ? array_merge(...array_values($all)) : $all[$step];
    }

    private function currencyOf(mixed $code): ?Currency
    {
        if (! is_string($code) || $code === '') {
            return null;
        }

        try {
            return $this->currencies->get(strtoupper($code));
        } catch (UnknownCurrency|InvalidArgumentException) {
            return null;
        }
    }
}

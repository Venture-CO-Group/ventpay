<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Coupons\CouponNotApplicable;
use App\Modules\Catalog\Domain\Coupons\CouponTerms;
use App\Modules\Catalog\Domain\Coupons\GrantedDiscount;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Coupons on PostgreSQL.
 *
 * The redemption limit is held by a conditional UPDATE rather than by reading
 * the counter and deciding: two requests for the last remaining redemption
 * both read "one left", and only one of them may get it.
 */
final class DatabaseCoupons implements Coupons
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
    ) {}

    public function create(
        string $code,
        CouponDuration $duration,
        ?Percentage $percentage = null,
        ?Money $amount = null,
        ?int $durationInPeriods = null,
        ?DateTimeInterface $redeemBy = null,
        ?int $maxRedemptions = null,
        bool $stackable = false,
        ?string $planId = null,
    ): string {
        if (($percentage === null) === ($amount === null)) {
            throw new InvalidArgumentException('A coupon is either a percentage or an amount, not both or neither.');
        }

        // Built through the domain type first, so a coupon that cannot be
        // applied cannot be stored either.
        $terms = $percentage !== null
            ? CouponTerms::percent($code, $percentage, $duration, $durationInPeriods)
            : CouponTerms::amount($code, $amount, $duration, $durationInPeriods);

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->table('coupons')->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'code' => $code,
            'percent_bp' => $terms->percentage?->basisPoints,
            'amount_minor' => $terms->amount?->amountMinor,
            'currency' => $terms->amount?->currency->code,
            'duration' => $duration->value,
            'duration_in_periods' => $terms->durationInPeriods,
            'redeem_by' => $redeemBy,
            'max_redemptions' => $maxRedemptions,
            'times_redeemed' => 0,
            'stackable' => $stackable,
            'active' => true,
            'plan_id' => $planId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    public function deactivate(string $code): void
    {
        $this->table('coupons')->where('code', $code)->update([
            'active' => false,
            'updated_at' => Date::now(),
        ]);
    }

    public function redeem(
        string $code,
        string $subscriptionId,
        ?string $planId = null,
        ?string $currency = null,
    ): GrantedDiscount {
        $coupon = $this->table('coupons')->where('code', $code)->first();

        if ($coupon === null || ! $coupon->active) {
            // Another tenant's coupon is "no such coupon" from here, and an
            // inactive one says the same: neither answer should tell the
            // caller that the code exists somewhere.
            throw CouponNotApplicable::unknown($code);
        }

        if ($coupon->redeem_by !== null && Date::parse((string) $coupon->redeem_by)->isPast()) {
            throw CouponNotApplicable::expired($code);
        }

        if ($coupon->plan_id !== null && $coupon->plan_id !== $planId) {
            throw CouponNotApplicable::wrongPlan($code);
        }

        if ($coupon->currency !== null && $currency !== null && $coupon->currency !== $currency) {
            throw CouponNotApplicable::wrongCurrency($code, (string) $coupon->currency, $currency);
        }

        $this->claimRedemption($coupon);

        $terms = $this->termsOf($coupon);
        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->table('discounts')->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'coupon_id' => (string) $coupon->id,
                'subscription_id' => $subscriptionId,
                // The terms, copied: from here the coupon row may change
                // without changing what this subscription was granted.
                'code' => $code,
                'percent_bp' => $terms->percentage?->basisPoints,
                'amount_minor' => $terms->amount?->amountMinor,
                'currency' => $terms->amount?->currency->code,
                'duration' => $terms->duration->value,
                'periods_remaining' => $terms->periodsRemainingAfterFirstUse(),
                'stackable' => (bool) $coupon->stackable,
                'applied_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw CouponNotApplicable::alreadyRedeemed($code);
        }

        $this->audit->record(
            action: 'discount.granted',
            resourceType: 'discount',
            resourceId: $id,
            actor: AuditActor::system(),
            changes: ['code' => $code, 'subscription_id' => $subscriptionId],
        );

        return new GrantedDiscount(
            id: $id,
            code: $code,
            subscriptionId: $subscriptionId,
            terms: $terms,
            periodsRemaining: $terms->periodsRemainingAfterFirstUse(),
        );
    }

    public function termsFor(string $subscriptionId): array
    {
        return $this->table('discounts')
            ->where('subscription_id', $subscriptionId)
            ->orderBy('applied_at')
            ->get()
            ->map(fn (object $row): CouponTerms => $this->termsOf($row))
            ->all();
    }

    /**
     * The limit, held by the row rather than by a read.
     */
    private function claimRedemption(object $coupon): void
    {
        $claimed = $this->table('coupons')
            ->where('id', (string) $coupon->id)
            ->where(function (Builder $query) {
                $query->whereNull('max_redemptions')
                    ->orWhereColumn('times_redeemed', '<', 'max_redemptions');
            })
            ->update([
                'times_redeemed' => $this->database->connection()->raw('times_redeemed + 1'),
                'updated_at' => Date::now(),
            ]);

        if ($claimed === 0) {
            throw CouponNotApplicable::exhausted((string) $coupon->code);
        }
    }

    private function termsOf(object $row): CouponTerms
    {
        $duration = CouponDuration::from((string) $row->duration);
        $periods = $row->duration_in_periods ?? null;

        if ($duration === CouponDuration::Repeating && $periods === null) {
            // A discount row stores what is left, not the original length.
            $periods = ((int) ($row->periods_remaining ?? 0)) + 1;
        }

        $terms = $row->percent_bp !== null
            ? CouponTerms::percent(
                (string) $row->code,
                Percentage::ofBasisPoints((int) $row->percent_bp),
                $duration,
                $periods === null ? null : (int) $periods,
            )
            : CouponTerms::amount(
                (string) $row->code,
                Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
                $duration,
                $periods === null ? null : (int) $periods,
            );

        return $row->stackable ? $terms->stackable() : $terms;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

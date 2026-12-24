<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Coupons\CouponNotApplicable;
use App\Modules\Catalog\Domain\Coupons\CouponTerms;
use App\Modules\Catalog\Domain\Coupons\GrantedDiscount;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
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
        private readonly CurrentActor $actors,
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

        if ($this->table('coupons')->where('code', $code)->exists()) {
            throw DuplicateCatalogEntry::coupon($code);
        }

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

        $this->audit->record(
            action: 'coupon.created',
            resourceType: 'coupon',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: [
                'code' => $code,
                'percent_bp' => $terms->percentage?->basisPoints,
                'amount_minor' => $terms->amount?->amountMinor,
                'duration' => $duration->value,
                'max_redemptions' => $maxRedemptions,
            ],
        );

        return $id;
    }

    public function deactivate(string $code): void
    {
        $couponId = (string) $this->table('coupons')->where('code', $code)->value('id');

        if ($couponId === '') {
            return;
        }

        $this->table('coupons')->where('id', $couponId)->update([
            'active' => false,
            'updated_at' => Date::now(),
        ]);

        // Withdrawing a coupon does not withdraw the discounts already
        // granted from it — which is exactly why this needs a record of who
        // did it and when.
        $this->audit->record(
            action: 'coupon.deactivated',
            resourceType: 'coupon',
            resourceId: $couponId,
            actor: $this->actors->actor(),
            changes: ['code' => $code],
        );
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

        if ($coupon->currency !== null && $coupon->currency !== $currency) {
            // Including when the caller passed nothing: an amount coupon that
            // does not know which currency it is discounting would only fail
            // later, inside the billing run.
            throw CouponNotApplicable::wrongCurrency(
                $code,
                (string) $coupon->currency,
                $currency ?? 'an unspecified currency'
            );
        }

        $terms = $this->termsOf($coupon);
        $id = (string) Str::uuid();
        $now = Date::now();

        // One transaction: the counter went up before the grant was written,
        // so a refused grant — a retry hitting the unique index — spent a
        // redemption anyway. A retrying job could exhaust a coupon for
        // everyone while creating a single discount.
        try {
            $this->database->connection()->transaction(function () use ($coupon, $id, $subscriptionId, $code, $terms, $now): void {
                $this->claimRedemption($coupon);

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
            });
        } catch (UniqueConstraintViolationException) {
            throw CouponNotApplicable::alreadyRedeemed($code);
        }

        $this->audit->record(
            action: 'discount.granted',
            resourceType: 'discount',
            resourceId: $id,
            actor: $this->actors->actor(),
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

    public function redeemableFor(string $couponId, string $planId, string $currency): ?CouponTerms
    {
        if (! Str::isUuid($couponId)) {
            return null;
        }

        $coupon = $this->table('coupons')->where('id', $couponId)->first();

        $refused = $coupon === null
            || ! $coupon->active
            || ($coupon->redeem_by !== null && Date::parse((string) $coupon->redeem_by)->isPast())
            || ($coupon->max_redemptions !== null && (int) $coupon->times_redeemed >= (int) $coupon->max_redemptions)
            || ($coupon->plan_id !== null && $coupon->plan_id !== $planId)
            || ($coupon->currency !== null && $coupon->currency !== $currency);

        return $refused ? null : $this->termsOf($coupon);
    }

    public function codeOf(string $couponId): ?string
    {
        if (! Str::isUuid($couponId)) {
            return null;
        }

        $code = $this->table('coupons')->where('id', $couponId)->value('code');

        return $code === null ? null : (string) $code;
    }

    public function termsFor(string $subscriptionId): array
    {
        return array_map(
            fn (GrantedDiscount $grant): CouponTerms => $grant->terms,
            $this->grantsFor($subscriptionId),
        );
    }

    public function grantsFor(string $subscriptionId): array
    {
        return $this->table('discounts')
            ->where('subscription_id', $subscriptionId)
            // Spent grants stay in the table — they are what a past invoice
            // was calculated from — but they no longer discount anything.
            ->whereNull('ended_at')
            ->orderBy('applied_at')
            ->get()
            ->map(fn (object $row): GrantedDiscount => new GrantedDiscount(
                id: (string) $row->id,
                code: (string) $row->code,
                subscriptionId: $subscriptionId,
                terms: $this->termsOf($row),
                periodsRemaining: $row->periods_remaining === null ? null : (int) $row->periods_remaining,
            ))
            ->all();
    }

    public function consumePeriod(string $subscriptionId, DateTimeInterface $periodStart): void
    {
        $now = Date::now();

        foreach ($this->grantsFor($subscriptionId) as $grant) {
            if ($grant->periodsRemaining === null) {
                // Forever has no counter to move.
                continue;
            }

            $columns = $grant->periodsRemaining > 0
                ? ['periods_remaining' => $grant->periodsRemaining - 1]
                // Zero meant "this period and no more", so the period that
                // just closed was its last.
                : ['ended_at' => $now];

            // The condition is the idempotency: a restarted billing run
            // reaching the same period again matches nothing and changes
            // nothing. Without it a retry would take a period of discount the
            // customer paid for, silently and unreconstructably.
            //
            // A backdated period — a correction run, a backfill — is also a
            // no-op, deliberately: never taking a period twice is the safe
            // direction, and a discount that should have ended earlier is
            // corrected by ending it, not by replaying the countdown.
            $this->table('discounts')
                ->where('id', $grant->id)
                ->where(function (Builder $query) use ($periodStart): void {
                    $query->whereNull('consumed_through')->orWhere('consumed_through', '<', $periodStart);
                })
                ->update($columns + ['consumed_through' => $periodStart, 'updated_at' => $now]);
        }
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
            // A discount row records what is left, not the original length;
            // the terms only need a positive number to be well formed, and
            // how many periods actually remain is on the grant.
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

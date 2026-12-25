<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

/**
 * The six pricing models of specifikáció 8.3.
 *
 * A closed enum rather than a string column with a comment: an unknown model
 * has to be a failure at the catalogue's edge, not a surprise in the middle of
 * a billing run.
 */
enum PricingModel: string
{
    case Flat = 'flat';
    case PerUnit = 'per_unit';
    case TieredGraduated = 'tiered_graduated';
    case TieredVolume = 'tiered_volume';
    case Package = 'package';
    case Metered = 'metered';

    public function isTiered(): bool
    {
        return $this === self::TieredGraduated || $this === self::TieredVolume;
    }

    /**
     * Whether a country may carry its own amount for this model (ADR 0008 3.).
     *
     * The fixed-amount models only: one number to replace, priced by the same
     * calculator. A tier table or a measurement has no such number.
     */
    public function isOverridable(): bool
    {
        return match ($this) {
            self::Flat, self::PerUnit, self::Package => true,
            self::TieredGraduated, self::TieredVolume, self::Metered => false,
        };
    }

    /**
     * Whether the amount depends on how much was used, which is only known
     * when the period closes.
     */
    public function isUsageBased(): bool
    {
        return $this === self::Metered;
    }

    /**
     * Whether this model carries a periodic fee that a day's worth can be
     * cut from.
     *
     * An allow-list with a reason on every arm, because the answer decides
     * whether money is split or invented. Asked of the model, not of whether
     * a single amount happens to be stored: `metered` and `package` both
     * store one, and it is a *unit* price, not a period's fee. Prorating
     * those produced a credit for a whole month against a charge of 26 Ft —
     * a month's fee handed back for moving onto a plan that never had one.
     */
    public function isProratableByDay(): bool
    {
        return match ($this) {
            // The period's fee, entire.
            self::Flat => true,
            // A fee per seat per period: multiplied by the seats, it is the
            // period's fee.
            self::PerUnit => true,
            // The amounts live on the tiers and depend on which bracket the
            // quantity lands in, which is a question about the whole period.
            self::TieredGraduated, self::TieredVolume => false,
            // A price per block of units consumed. Nothing is owed for
            // holding the plan, so there is nothing to give back.
            self::Package => false,
            // Known only when the period closes, and prorated by usage rather
            // than by day when it is.
            self::Metered => false,
        };
    }
}

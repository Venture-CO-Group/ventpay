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
     * Whether the amount depends on how much was used, which is only known
     * when the period closes.
     */
    public function isUsageBased(): bool
    {
        return $this === self::Metered;
    }
}

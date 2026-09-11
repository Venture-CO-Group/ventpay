<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use InvalidArgumentException;

/**
 * One band of a tiered price.
 *
 * `upTo` is inclusive and null means "everything above" — exactly one tier may
 * say that, and it has to be the last one.
 */
final readonly class Tier
{
    public function __construct(
        public ?int $upTo,
        public int $unitAmountMinor,
        /** Charged once when the tier is reached, on top of the per-unit amount. */
        public int $flatAmountMinor = 0,
    ) {
        if ($upTo !== null && $upTo <= 0) {
            throw new InvalidArgumentException('A tier boundary has to be positive.');
        }

        if ($unitAmountMinor < 0 || $flatAmountMinor < 0) {
            throw new InvalidArgumentException('A tier amount cannot be negative.');
        }
    }

    public function isUnbounded(): bool
    {
        return $this->upTo === null;
    }
}

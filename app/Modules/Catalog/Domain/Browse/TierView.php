<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Browse;

use App\Modules\Platform\Domain\Money\Money;

final readonly class TierView
{
    public function __construct(
        /** Inclusive; null is "everything above". */
        public ?int $upTo,
        public Money $unitAmount,
        public Money $flatAmount,
    ) {}
}

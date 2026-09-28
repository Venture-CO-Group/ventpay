<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * What was taken back from a paid lot: its unspent tokens, and the part of
 * the lot's value they carried (M6.4b PR 6).
 */
final readonly class RevokedTokens
{
    public function __construct(
        public int $tokens,
        public Money $value,
    ) {}
}

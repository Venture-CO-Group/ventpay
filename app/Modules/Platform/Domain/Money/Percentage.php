<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use InvalidArgumentException;

/**
 * A rate in basis points, so 27% is 2700 and 27.5% is 2750.
 *
 * Basis points rather than a float: a tax rate is exact, and a float 0.27 is
 * not 27 hundredths. Nothing here is allowed to be approximately right.
 */
final readonly class Percentage
{
    public const SCALE = 10_000;

    private function __construct(public int $basisPoints)
    {
        if ($basisPoints < 0) {
            throw new InvalidArgumentException("A percentage cannot be negative, got {$basisPoints} bp.");
        }
    }

    public static function ofBasisPoints(int $basisPoints): self
    {
        return new self($basisPoints);
    }

    public static function fromPercent(int $percent): self
    {
        return new self($percent * 100);
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function plus(self $other): self
    {
        return new self($this->basisPoints + $other->basisPoints);
    }

    public function minus(self $other): self
    {
        return new self($this->basisPoints - $other->basisPoints);
    }

    public function isZero(): bool
    {
        return $this->basisPoints === 0;
    }
}

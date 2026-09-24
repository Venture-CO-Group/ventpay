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

    /**
     * 10 000% — far past any tax rate or discount, and low enough that a rate
     * times an amount cannot leave the 64-bit range on its own. An unbounded
     * value used to overflow into a raw TypeError inside netOf.
     */
    public const MAX_BASIS_POINTS = 1_000_000;

    private function __construct(public int $basisPoints)
    {
        if ($basisPoints < 0) {
            throw new InvalidArgumentException("A percentage cannot be negative, got {$basisPoints} bp.");
        }

        if ($basisPoints > self::MAX_BASIS_POINTS) {
            throw new InvalidArgumentException(
                'A percentage above '.self::MAX_BASIS_POINTS." bp is not a rate, got {$basisPoints} bp."
            );
        }
    }

    public static function ofBasisPoints(int $basisPoints): self
    {
        return new self($basisPoints);
    }

    public static function fromPercent(int $percent): self
    {
        try {
            return new self(Rounding::multiply($percent, 100));
        } catch (AmountOutOfRange) {
            throw new InvalidArgumentException("{$percent}% is not a usable rate.");
        }
    }

    public static function zero(): self
    {
        return new self(0);
    }

    public function plus(self $other): self
    {
        return new self(Rounding::add($this->basisPoints, $other->basisPoints));
    }

    public function minus(self $other): self
    {
        return new self(Rounding::subtract($this->basisPoints, $other->basisPoints));
    }

    public function isZero(): bool
    {
        return $this->basisPoints === 0;
    }

    /**
     * "20%", "12.5%", "0.01%" — for a screen, which does not divide. Exact:
     * integer division of the basis points, trailing zeros of the fraction
     * dropped, never a float.
     */
    public function formatted(): string
    {
        // Not abs(): the digits carry no sign, so stripping it is exact.
        $digits = ltrim((string) $this->basisPoints, '-');
        $sign = $this->basisPoints < 0 ? '-' : '';
        $whole = intdiv((int) $digits, 100);
        $fraction = rtrim(str_pad((string) ((int) $digits % 100), 2, '0', STR_PAD_LEFT), '0');

        return $sign.$whole.($fraction === '' ? '' : '.'.$fraction).'%';
    }
}

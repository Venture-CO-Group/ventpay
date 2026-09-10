<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use InvalidArgumentException;

/**
 * An ISO 4217 code and its minor-unit exponent.
 *
 * The exponent is carried explicitly, never assumed: the minor unit is not
 * always a hundredth. HUF has none — storing forint in fillér is wrong twice
 * over, about reality and about the gateway.
 */
final readonly class Currency
{
    private const MAX_EXPONENT = 4;

    public function __construct(
        public string $code,
        public int $exponent,
    ) {
        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new InvalidArgumentException("A currency code is three uppercase letters, got '{$code}'.");
        }

        if ($exponent < 0 || $exponent > self::MAX_EXPONENT) {
            throw new InvalidArgumentException('A currency exponent is 0..'.self::MAX_EXPONENT.", got {$exponent}.");
        }
    }

    /**
     * The number of minor units in one major unit: 100 for EUR, 1 for HUF.
     */
    public function minorUnits(): int
    {
        return 10 ** $this->exponent;
    }

    public function is(self $other): bool
    {
        return $this->code === $other->code && $this->exponent === $other->exponent;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use InvalidArgumentException;

/**
 * What a coupon promises, frozen at the moment it is applied.
 *
 * Specifikáció 8.4: the applied discount is its own record, not a pointer at
 * the coupon row — a coupon may be edited or withdrawn later, and that must
 * not silently change what an existing subscription was granted.
 */
final readonly class CouponTerms
{
    private function __construct(
        public string $code,
        public ?Percentage $percentage,
        public ?Money $amount,
        public CouponDuration $duration,
        public ?int $durationInPeriods,
        public bool $isStackable,
    ) {}

    public static function percent(
        string $code,
        Percentage $percentage,
        CouponDuration $duration,
        ?int $durationInPeriods = null,
    ): self {
        if ($percentage->isZero() || $percentage->basisPoints > 10_000) {
            throw new InvalidArgumentException('A percentage coupon discounts between 0 and 100 percent.');
        }

        return new self($code, $percentage, null, $duration, self::periods($duration, $durationInPeriods), false);
    }

    public static function amount(
        string $code,
        Money $amount,
        CouponDuration $duration,
        ?int $durationInPeriods = null,
    ): self {
        if (! $amount->isPositive()) {
            throw new InvalidArgumentException('An amount coupon discounts a positive amount.');
        }

        return new self($code, null, $amount, $duration, self::periods($duration, $durationInPeriods), false);
    }

    public function stackable(): self
    {
        return new self(
            $this->code,
            $this->percentage,
            $this->amount,
            $this->duration,
            $this->durationInPeriods,
            true,
        );
    }

    public function isPercentage(): bool
    {
        return $this->percentage !== null;
    }

    /**
     * How many further periods this discount survives once it has been used.
     * Null means forever, which is not a number and must not be stored as one.
     */
    public function periodsRemainingAfterFirstUse(): ?int
    {
        return match ($this->duration) {
            CouponDuration::Once => 0,
            CouponDuration::Repeating => (int) $this->durationInPeriods - 1,
            CouponDuration::Forever => null,
        };
    }

    private static function periods(CouponDuration $duration, ?int $durationInPeriods): ?int
    {
        if ($duration !== CouponDuration::Repeating) {
            return null;
        }

        if ($durationInPeriods === null || $durationInPeriods < 1) {
            throw new InvalidArgumentException('A repeating coupon needs the number of periods it repeats for.');
        }

        return $durationInPeriods;
    }
}

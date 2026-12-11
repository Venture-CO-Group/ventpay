<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use InvalidArgumentException;

/**
 * The tenant's platform fee (ADR 0012 2.): `fixed` + `percent_bps` of the
 * charge, with ONE rounding — down — and strictly less than the charge.
 *
 * From the tenant's setting only; never per request, never per merchant. It
 * stays 0 until the chart of accounts has an approved line for it
 * (HUMAN-QUEUE #153), and 0 is never sent to the provider.
 *
 * bcmath, not PHP integers: amount × basis points leaves the 64-bit range at
 * amounts a forint ledger can hold, and PHP answers an overflow with a float.
 */
final readonly class PlatformFeeSchedule
{
    private function __construct(
        public int $percentBasisPoints,
        public Money $fixed,
    ) {
        if ($percentBasisPoints < 0 || $percentBasisPoints >= Percentage::SCALE) {
            throw new InvalidArgumentException("A platform fee rate is 0..9999 bp, got {$percentBasisPoints}.");
        }

        if ($fixed->isNegative()) {
            throw new InvalidArgumentException('A fixed platform fee cannot be negative.');
        }
    }

    public static function of(int $percentBasisPoints, Money $fixed): self
    {
        return new self($percentBasisPoints, $fixed);
    }

    public static function none(Currency $currency): self
    {
        return new self(0, Money::zero($currency));
    }

    public function isNone(): bool
    {
        return $this->percentBasisPoints === 0 && $this->fixed->isZero();
    }

    /**
     * @throws PlatformFeeExceedsCharge when the fee would not be less than the charge
     */
    public function feeFor(Money $charge): Money
    {
        if (! $charge->isPositive()) {
            throw new InvalidArgumentException('A platform fee is taken from a positive charge.');
        }

        if ($charge->currency->code !== $this->fixed->currency->code) {
            throw CurrencyMismatch::between($this->fixed->currency, $charge->currency);
        }

        $percentPart = bcdiv(
            bcmul((string) $charge->amountMinor, (string) $this->percentBasisPoints, 0),
            (string) Percentage::SCALE,
            0,
        );

        $fee = bcadd($percentPart, (string) $this->fixed->amountMinor, 0);

        if (bccomp($fee, (string) $charge->amountMinor, 0) >= 0) {
            throw PlatformFeeExceedsCharge::forCharge();
        }

        // Below the charge, so it fits an int.
        return Money::of((int) $fee, $charge->currency);
    }
}

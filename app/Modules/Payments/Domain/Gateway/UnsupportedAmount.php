<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * An amount a gateway will not take, refused before it is sent.
 *
 * The provider would refuse it too, but its message names its own constraint
 * in its own vocabulary — "amount must be a positive integer", against an
 * amount nobody in this codebase wrote. Refusing here names the internal
 * amount and the rule it broke.
 */
final class UnsupportedAmount extends InvalidArgumentException
{
    public static function notPositive(Money $amount): self
    {
        return new self(
            "A gateway charge must be a positive amount; {$amount->amountMinor} "
            ."{$amount->currency->code} is not."
        );
    }

    public static function wrongExponent(Money $amount, int $expected): self
    {
        return new self(
            "{$amount->currency->code} is configured with exponent {$amount->currency->exponent}, "
            ."but this gateway's conversion is defined for exponent {$expected}. Sending it would "
            .'be out by a factor of a hundred in one direction or the other.'
        );
    }

    public static function tooLarge(Money $amount): self
    {
        return new self(
            "{$amount->amountMinor} {$amount->currency->code} is large enough that converting it for "
            .'this gateway would overflow into a float, and a float amount of money is the first '
            .'prohibition. An amount this size is a bug upstream, not a customer.'
        );
    }

    public static function notDivisible(int $amount, string $currency, int $divisor): self
    {
        return new self(
            "The gateway returned {$amount} {$currency}, which is not a multiple of {$divisor}. "
            .'The rule this adapter converts by no longer holds, and rounding it here would be a '
            .'silent loss on every transaction.'
        );
    }
}

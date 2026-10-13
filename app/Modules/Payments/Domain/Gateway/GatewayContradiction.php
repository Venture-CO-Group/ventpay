<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;
use RuntimeException;

/**
 * The provider answered something that cannot be true of what we asked.
 *
 * Not a decline and not an outage: a decline is an answer, and this is a
 * response that contradicts the request. A refund larger than the one asked
 * for, a different currency, a success with no amount at all.
 *
 * Loud, because the alternative is recording the provider's number as ours.
 * The adapter is the only layer that sees the request and the response
 * together — after this, the core has only the response, and a refund of
 * 99 000 HUF looks exactly like a refund of 99 000 HUF that somebody asked
 * for.
 */
final class GatewayContradiction extends RuntimeException
{
    public static function amount(Money $asked, Money $answered): self
    {
        return new self(
            "The gateway answered {$answered->amountMinor} {$answered->currency->code} to a request for "
            ."{$asked->amountMinor} {$asked->currency->code}. Recording its figure as ours is how a "
            .'wrong amount becomes a settled one.'
        );
    }

    public static function currency(string $asked, string $answered): self
    {
        return new self(
            "The gateway answered in {$answered} to a request in {$asked}. The amounts are not "
            .'comparable, and treating the minor units as interchangeable is a factor of a few hundred.'
        );
    }

    public static function differentObject(string $asked, string $answered): self
    {
        return new self(
            "The gateway was asked about {$asked} and answered about {$answered}. Recording that "
            .'answer would move one payment on another payment\'s evidence.'
        );
    }

    /**
     * A card or a checkout that the provider files under another customer
     * than the one we know it by. Stored, it would put somebody else's card
     * on this customer's renewals.
     */
    public static function differentCustomer(string $object, string $expected, ?string $answered): self
    {
        $answered ??= 'nobody';

        return new self(
            "The gateway files {$object} under {$answered}, and we know it as {$expected}'s. Recording "
            .'it would charge one customer\'s renewals to another customer\'s card.'
        );
    }

    public static function unusableSetup(string $checkout): self
    {
        return new self(
            "Checkout {$checkout} is complete and saved no card fit for renewals. Storing it would "
            .'promise charges the provider will refuse.'
        );
    }

    public static function missingAmount(Money $asked): self
    {
        return new self(
            'The gateway reported success with no amount. Falling back to the '
            ."{$asked->amountMinor} {$asked->currency->code} we asked for records as settled a figure "
            .'nobody confirmed.'
        );
    }
}

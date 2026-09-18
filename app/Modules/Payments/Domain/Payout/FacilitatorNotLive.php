<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payout;

use RuntimeException;

/**
 * The facilitator capability was asked for while it is switched off.
 *
 * Its own type rather than a bare `RuntimeException`, because the caller has a
 * decision to make: this is not an outage and not a failure, it is a capability
 * the deployment does not have. A screen can say so; a retry cannot fix it.
 */
final class FacilitatorNotLive extends RuntimeException
{
    public static function of(string $operation): self
    {
        return new self(
            "Facilitator mode is off, so ventPay holds no money and cannot {$operation}. "
            .'Today the money goes to the merchant\'s own provider account and never passes '
            .'through here. Turning FACILITATOR_LIVE on is a human decision with a licence '
            .'behind it, not a configuration change.'
        );
    }
}

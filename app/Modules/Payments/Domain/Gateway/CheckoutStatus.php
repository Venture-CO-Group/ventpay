<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * Where a hosted checkout stands, in the core's own words.
 *
 * Three states, because that is all a setup-only checkout has: the customer
 * has not finished yet, has finished, or the page timed out unused.
 */
enum CheckoutStatus: string
{
    case Open = 'open';
    case Complete = 'complete';
    case Expired = 'expired';
}

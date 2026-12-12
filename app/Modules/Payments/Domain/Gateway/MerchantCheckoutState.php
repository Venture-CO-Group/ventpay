<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * Where a merchant checkout stands, in ventPay's words.
 */
enum MerchantCheckoutState: string
{
    /** Still open on the hosted page; nothing to record yet. */
    case Open = 'open';
    /** The guest finished, the money is still on its way (a delayed method). */
    case Processing = 'processing';
    case Paid = 'paid';
    /** A delayed method finished and failed. */
    case Failed = 'failed';
    case Expired = 'expired';
}

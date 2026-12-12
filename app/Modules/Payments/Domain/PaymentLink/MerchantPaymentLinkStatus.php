<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

/**
 * A payment link's life (ADR 0012 7.): open until its first successful
 * payment (`paid`), its time (`expired`) or the caller's revocation.
 */
enum MerchantPaymentLinkStatus: string
{
    case Open = 'open';
    case Paid = 'paid';
    case Expired = 'expired';
    case Revoked = 'revoked';
}

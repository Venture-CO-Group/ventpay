<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

/**
 * Who started a refund: through ventPay (api), or the merchant on the provider's own dashboard (provider, ADR 0012 3.4 (b)).
 */
enum RefundOrigin: string
{
    case Api = 'api';
    case Provider = 'provider';
}

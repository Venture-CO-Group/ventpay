<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use Illuminate\Support\Carbon;

/**
 * The recorded payment and ventPay's own link to the hosted page
 * (`/r/{token}`) — the provider's address never leaves ventPay.
 */
final readonly class StartedMerchantCheckout
{
    public function __construct(
        public MerchantPaymentView $payment,
        public string $redirectUrl,
        public Carbon $expiresAt,
    ) {}
}

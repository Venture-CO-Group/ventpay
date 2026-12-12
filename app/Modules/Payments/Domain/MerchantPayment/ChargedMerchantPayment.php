<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use Illuminate\Support\Carbon;

/**
 * An off-session charge's outcome: the payment, and — when the issuer wants
 * the guest — ventPay's own link to the hosted page they finish on.
 */
final readonly class ChargedMerchantPayment
{
    public function __construct(
        public MerchantPaymentView $payment,
        public ?string $actionUrl,
        public ?Carbon $actionExpiresAt,
    ) {}
}

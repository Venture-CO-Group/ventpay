<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A refund on a MERCHANT'S account (ADR 0012 2., Connect V4b), of the charge
 * behind `intentReference`. `refundPlatformFee` asks the provider to give the
 * fee's proportional part back with it; it is asked only when there is a fee
 * (the fee is zero until HUMAN-QUEUE #153, and a zero is not sent).
 *
 * The key is the refund row's own (`merchant-refund:<id>`, ADR 0012 12.), so
 * a replay of the same refund is the same request — the same parameters
 * included, which is why the reason is stored with the row.
 */
final readonly class MerchantRefundRequest
{
    public function __construct(
        public string $accountReference,
        public string $intentReference,
        public string $refundId,
        public Money $amount,
        public bool $refundPlatformFee,
        public ?MerchantRefundReason $reason,
        public string $idempotencyKey,
    ) {}
}

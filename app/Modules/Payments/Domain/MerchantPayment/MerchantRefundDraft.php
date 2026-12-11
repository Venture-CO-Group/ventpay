<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A refund on a merchant payment, as the provider reports it on read-back.
 * The provider reference is the refund's identity: the same one twice is the
 * same refund (a redelivered event), never a second one.
 */
final readonly class MerchantRefundDraft
{
    public function __construct(
        public Money $amount,
        public RefundOrigin $origin,
        public MerchantRefundStatus $status,
        public string $providerReference,
    ) {}
}

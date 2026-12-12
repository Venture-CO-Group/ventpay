<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A mirrored merchant refund as `/v1` shows it: no provider reference.
 */
final readonly class MerchantRefundView
{
    public function __construct(
        public string $id,
        public string $paymentId,
        public Money $amount,
        public Money $platformFeeRefunded,
        public MerchantRefundStatus $status,
        public RefundOrigin $origin,
        public ?MerchantRefundReason $reason,
        public DateTimeImmutable $createdAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A mirrored merchant payment as the domain reads it. No provider name and no
 * provider reference: what `/v1` will one day show is built from this.
 */
final readonly class MerchantPaymentView
{
    public function __construct(
        public string $id,
        public string $merchantId,
        public string $customerId,
        public MerchantPaymentPurpose $purpose,
        public MerchantPaymentStatus $status,
        public Money $amount,
        public Money $amountRefunded,
        public Money $platformFee,
        public Money $platformFeeRefunded,
        public bool $offSession,
        public bool $disputed,
        public ?MerchantPaymentFailureCode $failureCode,
        public ?string $externalRef,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $succeededAt,
        public ?MerchantPaymentMethodView $paymentMethod = null,
    ) {}
}

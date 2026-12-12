<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/** A payment link as `/v1` shows it: no token, no guest. */
final readonly class MerchantPaymentLinkView
{
    public function __construct(
        public string $id,
        public string $merchantId,
        public MerchantPaymentLinkStatus $status,
        public Money $amount,
        public MerchantPaymentPurpose $purpose,
        public ?string $merchantPaymentId,
        public DateTimeImmutable $expiresAt,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A refund on a merchant's account as the provider answered or reports it
 * when asked — never a webhook payload's word. `chargeReference` is the
 * charge it gives back, by which ventPay decides whether the refund is on a
 * payment of its own (ADR 0012 11.: a refund on a known charge may be
 * `origin: provider`; any other is the merchant's own business).
 */
final readonly class MerchantRefundReadback
{
    public function __construct(
        public string $reference,
        public string $accountReference,
        public bool $livemode,
        public ?string $chargeReference,
        public Money $amount,
        public MerchantRefundStatus $status,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\MerchantPayment\DisputeReasonCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeStatus;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A dispute on a merchant's account as the provider reports it when asked —
 * never a webhook payload's word (4. tiltás). `chargeReference` is the
 * disputed charge, by which ventPay decides whether the dispute is on a
 * payment of its own (ADR 0012 11.: a dispute on a known charge is mirrored;
 * any other is the merchant's own business). Status and reason are already
 * ventPay's closed lists, never the provider's words.
 */
final readonly class MerchantDisputeReadback
{
    public function __construct(
        public string $reference,
        public string $accountReference,
        public bool $livemode,
        public ?string $chargeReference,
        public Money $amount,
        public MerchantDisputeStatus $status,
        public DisputeReasonCode $reason,
        public ?DateTimeImmutable $evidenceDueBy,
        public bool $fundsWithdrawn,
        /** An inquiry, not (yet) a chargeback: it may escalate (review B2). */
        public bool $inquiry = false,
    ) {}
}

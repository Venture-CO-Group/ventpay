<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;
use DateTimeImmutable;

/**
 * A dispute on a merchant payment, as the provider reports it on read-back;
 * recorded again with a later status, it moves the same dispute. V4c adds the
 * evidence deadline and whether the money was ever withdrawn.
 */
final readonly class MerchantDisputeDraft
{
    public function __construct(
        public Money $amount,
        public DisputeReasonCode $reason,
        public MerchantDisputeStatus $status,
        public string $providerReference,
        public ?DateTimeImmutable $evidenceDueBy = null,
        public bool $fundsWithdrawn = false,
        /** An inquiry, not (yet) a chargeback: it may escalate (review B2). */
        public bool $inquiry = false,
    ) {}
}

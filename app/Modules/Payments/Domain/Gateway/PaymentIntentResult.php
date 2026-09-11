<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

final readonly class PaymentIntentResult
{
    public function __construct(
        public string $reference,
        public PaymentIntentStatus $status,
        public Money $amount,
        public ?string $clientSecret = null,
        /** Where the customer finishes a 3DS challenge, when one is needed. */
        public ?string $requiresActionUrl = null,
        /** The adapter's own failure code, mapped, never the provider's raw text. */
        public ?string $failureCode = null,
    ) {}
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A renewal: merchant-initiated, against a stored mandate (specifikáció 12.3).
 *
 * The mandate reference is required, not optional. A recurring charge without
 * a record of what the customer agreed to is the disputable kind.
 */
final readonly class OffSessionRequest
{
    public function __construct(
        public Money $amount,
        public string $customerReference,
        public string $paymentMethodToken,
        public string $mandateReference,
        public string $idempotencyKey,
    ) {}
}

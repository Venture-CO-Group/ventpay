<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * A merchant-initiated charge with nothing behind it.
 *
 * Specifikáció 12.3: every stored payment method carries a mandate — when the
 * customer agreed, to what wording, and from which country. Without it the
 * charge is disputable, and a dispute we cannot answer costs the fee as well
 * as the money.
 */
final class NoMandate extends RuntimeException implements Conflict
{
    public static function forMethod(string $paymentMethodId): self
    {
        return new self(
            "Payment method {$paymentMethodId} has no mandate on record, so it cannot be charged while "
            .'the customer is away. A charge nobody agreed to is a chargeback with no defence.'
        );
    }

    public function problemType(): string
    {
        return 'no-mandate';
    }
}

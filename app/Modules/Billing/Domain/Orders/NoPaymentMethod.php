<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * A token package is charged off-session, on a card the customer gave a
 * mandate for. Without one there is nothing to charge, and an order raised
 * anyway would be an invoice nobody collects.
 */
final class NoPaymentMethod extends RuntimeException implements Unprocessable
{
    public static function forCustomer(): self
    {
        return new self('The customer has no payment method with a mandate to charge the order to.');
    }

    public function problemType(): string
    {
        return 'no-payment-method';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * An order key binds its order for good: the order is the document, and the
 * document lives for years while the idempotency record lives for a day. The
 * same key for another customer or package, even long after, is refused.
 */
final class OrderKeyReused extends RuntimeException implements Unprocessable
{
    public static function forAnotherSale(): self
    {
        return new self('This Idempotency-Key already placed an order for another customer or package.');
    }

    public function problemType(): string
    {
        return 'idempotency-key-reused';
    }

    public function problemParameters(): array
    {
        return [];
    }
}

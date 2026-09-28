<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A credit note on a token order: the unspent tokens taken back, and the
 * credit note's net, tax and gross.
 */
final readonly class TokenCredit
{
    public function __construct(
        public int $tokens,
        public Money $net,
        public Money $tax,
        public Money $gross,
    ) {}
}

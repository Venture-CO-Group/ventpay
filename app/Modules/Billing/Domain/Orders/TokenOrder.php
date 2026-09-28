<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Orders;

use App\Modules\Billing\Domain\Documents\TokenPackageSale;

/**
 * A token package order: the sale and where it stands.
 */
final readonly class TokenOrder
{
    public function __construct(
        public TokenPackageSale $sale,
        public TokenOrderStatus $status,
    ) {}
}

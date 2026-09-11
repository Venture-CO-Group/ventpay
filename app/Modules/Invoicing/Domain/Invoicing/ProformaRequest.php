<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;

final readonly class ProformaRequest
{
    public function __construct(
        public string $documentReference,
        public string $buyerName,
        public Money $total,
        public string $idempotencyKey,
    ) {}
}

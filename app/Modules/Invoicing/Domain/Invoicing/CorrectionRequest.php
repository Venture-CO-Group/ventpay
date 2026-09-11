<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;

/** A partial refund or a data fix — never a full reversal (spec 13.3). */
final readonly class CorrectionRequest
{
    public function __construct(
        public string $number,
        public string $reason,
        public Money $correctedTotal,
    ) {}
}

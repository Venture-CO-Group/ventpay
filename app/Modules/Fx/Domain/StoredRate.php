<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

/**
 * A quotation as it is kept: the rate as a decimal string, never a float.
 */
final readonly class StoredRate
{
    public function __construct(
        public string $id,
        public string $currency,
        public int $unit,
        public string $rate,
        public string $quoteDate,
        public string $source,
    ) {}
}

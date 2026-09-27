<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A token package as the catalogue sells it (M6.4b).
 *
 * The tax rate KIND, never a rate: the Tax module decides the rate at the
 * moment of sale, and this is only what it is asked for.
 */
final readonly class TokenPackageRef
{
    public function __construct(
        public string $id,
        public string $productKey,
        public string $key,
        public string $name,
        public int $tokenCount,
        public ?int $expiresAfterDays,
        public string $taxRateKind,
        public Money $price,
        public bool $active,
        public ?string $publishedAt = null,
    ) {}

    public function isPublished(): bool
    {
        return $this->publishedAt !== null;
    }

    /**
     * Published and on sale. A draft can change under an order, and a
     * package taken off sale is not offered again.
     */
    public function isSellable(): bool
    {
        return $this->isPublished() && $this->active;
    }
}

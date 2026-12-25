<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A stored price, with the definition the calculator runs on.
 */
final readonly class PriceRef
{
    public function __construct(
        public string $id,
        public string $planVersionId,
        public string $currency,
        public string $interval,
        public int $intervalCount,
        public PriceDefinition $definition,
        /** Null for tiered prices, where the amounts live on the tiers. */
        public ?Money $amount = null,
    ) {}

    /**
     * The same price at a country's amount (ADR 0008 3.). The id stays the
     * base price's: a subscription's item points at the price, never at an
     * override row.
     */
    public function withAmount(Money $amount): self
    {
        return new self(
            $this->id,
            $this->planVersionId,
            $this->currency,
            $this->interval,
            $this->intervalCount,
            $this->definition->withAmount($amount),
            $amount,
        );
    }
}

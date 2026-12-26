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
        /** Whether `amount` already contains the tax (M7.4); an override inherits it. */
        public TaxBehavior $taxBehavior = TaxBehavior::Exclusive,
    ) {}

    /**
     * The same price at a country's amount (ADR 0008 3.). The id stays the
     * base price's: a subscription's item points at the price, never at an
     * override row.
     */
    public function withAmount(Money $amount): self
    {
        // Every property by name, the amount and its definition swapped: a
        // field added later (tax_behavior) is carried automatically.
        return new self(...[
            ...get_object_vars($this),
            'definition' => $this->definition->withAmount($amount),
            'amount' => $amount,
        ]);
    }

    /**
     * The same price in another currency at a derived amount (HUMAN-QUEUE #178
     * (e)). The id stays the base price's — there is no row of the other
     * currency, and a subscription's item points at the price it was derived from.
     */
    public function inCurrency(Money $amount): self
    {
        return new self(...[
            ...get_object_vars($this),
            'currency' => $amount->currency->code,
            'definition' => $this->definition->inCurrency($amount),
            'amount' => $amount,
        ]);
    }
}

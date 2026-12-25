<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use InvalidArgumentException;

/**
 * A country override that cannot exist (ADR 0008 3.).
 *
 * The wizard maps it to its `invalid` code; nothing about the reason needs to
 * reach a customer, only the person drafting the plan.
 */
final class PriceOverrideRefused extends InvalidArgumentException
{
    public static function model(string $model): self
    {
        return new self("A '{$model}' price cannot carry a country override: only a fixed amount can.");
    }

    public static function currency(): self
    {
        return new self('The override is in a different currency than its price.');
    }

    public static function country(string $input): self
    {
        // The input is not echoed: it is whatever the caller typed.
        return new self('That is not an assigned ISO 3166-1 alpha-2 country code.');
    }

    public static function unknownPrice(string $priceId): self
    {
        return new self("No price {$priceId} in this tenant.");
    }
}

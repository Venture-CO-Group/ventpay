<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use InvalidArgumentException;

/**
 * This price cannot carry that quantity (v1.33.0).
 *
 * Refused where a quantity is first asked for — a checkout, a seat change —
 * rather than at the first billing run, where a quantity the price cannot be
 * put on would be a failed invoice for a customer who already paid for a
 * page that accepted it.
 */
final class QuantityRefused extends InvalidArgumentException implements Unprocessable
{
    private function __construct(
        string $message,
        private readonly string $type,
        private readonly PricingModel $model,
        private readonly int $quantity,
    ) {
        parent::__construct($message);
    }

    public static function notApplicable(PricingModel $model, int $quantity): self
    {
        return new self(
            sprintf('A %s price carries no seat quantity; %d was asked for.', $model->value, $quantity),
            'quantity-not-applicable',
            $model,
            $quantity,
        );
    }

    public static function aboveTiers(PricingModel $model, int $quantity): self
    {
        return new self(
            sprintf('A quantity of %d is above what the %s price\'s tiers can price.', $quantity, $model->value),
            'quantity-above-price-tiers',
            $model,
            $quantity,
        );
    }

    public static function belowOne(PricingModel $model, int $quantity): self
    {
        return new self(
            sprintf('A quantity of %d is below the minimum of one.', $quantity),
            'quantity-below-minimum',
            $model,
            $quantity,
        );
    }

    public function problemType(): string
    {
        return $this->type;
    }

    /**
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return ['pricing_model' => $this->model->value, 'quantity' => $this->quantity];
    }
}

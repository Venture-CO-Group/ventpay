<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Pricing;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * A price, as the catalogue holds it: one model, one currency, and whatever
 * that model needs.
 *
 * Validated on construction, because a malformed tier table is cheap to catch
 * here and expensive to find in a billing run.
 */
final readonly class PriceDefinition
{
    /**
     * @param  list<Tier>  $tiers
     */
    private function __construct(
        public PricingModel $model,
        public Currency $currency,
        public ?Money $amount = null,
        public array $tiers = [],
        public ?int $packageSize = null,
        public ?string $meterKey = null,
    ) {
        if ($model->isTiered()) {
            $this->assertTiersAreSane();
        }
    }

    public static function flat(Money $amount): self
    {
        return new self(PricingModel::Flat, $amount->currency, $amount);
    }

    public static function perUnit(Money $unitAmount): self
    {
        return new self(PricingModel::PerUnit, $unitAmount->currency, $unitAmount);
    }

    /**
     * @param  list<Tier>  $tiers
     */
    public static function tiered(PricingModel $model, Currency $currency, array $tiers): self
    {
        if (! $model->isTiered()) {
            throw new InvalidArgumentException("'{$model->value}' is not a tiered model.");
        }

        return new self($model, $currency, tiers: $tiers);
    }

    public static function package(Money $packageAmount, int $packageSize): self
    {
        if ($packageSize <= 0) {
            throw new InvalidArgumentException('A package has to contain at least one unit.');
        }

        return new self(PricingModel::Package, $packageAmount->currency, $packageAmount, packageSize: $packageSize);
    }

    public static function metered(Money $unitAmount, string $meterKey): self
    {
        if ($meterKey === '') {
            throw new InvalidArgumentException('A metered price needs the meter it reads.');
        }

        return new self(PricingModel::Metered, $unitAmount->currency, $unitAmount, meterKey: $meterKey);
    }

    /**
     * The same price at another amount — a country override (ADR 0008 3.).
     *
     * Only a fixed-unit model has ONE amount to replace: flat, per-unit, and
     * package. A tiered price has a table, and a metered one is billed after
     * the fact from usage; an override on either would be a second pricing
     * model by the back door (ADR 0008, open question 3).
     *
     * The model, the package size and the currency stay the base price's, so
     * the one calculator prices the override exactly as it prices the price.
     */
    public function withAmount(Money $amount): self
    {
        if (! $this->model->isOverridable()) {
            throw new InvalidArgumentException("A '{$this->model->value}' price has no single amount to override.");
        }

        if (! $amount->currency->is($this->currency)) {
            throw new InvalidArgumentException('The override is in a different currency than the price.');
        }

        // Every property by name, the amount swapped: a field added later is
        // carried without anyone remembering to list it here.
        return new self(...[...get_object_vars($this), 'amount' => $amount]);
    }

    /**
     * The same price in another currency at a derived amount (HUMAN-QUEUE #178
     * (e)) — an FX-derived price. Fixed-unit models only, for the reason
     * `withAmount()` gives: a tier table or a usage price has no single amount
     * to convert, and converting each tier would be a second pricing model.
     */
    public function inCurrency(Money $amount): self
    {
        if (! $this->model->isOverridable()) {
            throw new InvalidArgumentException("A '{$this->model->value}' price has no single amount to convert.");
        }

        return new self(...[...get_object_vars($this), 'currency' => $amount->currency, 'amount' => $amount]);
    }

    /**
     * The tier table has to be ordered, gapless and closed at exactly one end.
     * Every one of those is a wrong invoice if it slips through.
     */
    private function assertTiersAreSane(): void
    {
        if ($this->tiers === []) {
            throw new InvalidArgumentException('A tiered price needs at least one tier.');
        }

        $previous = 0;
        $last = count($this->tiers) - 1;

        foreach ($this->tiers as $index => $tier) {
            if ($tier->isUnbounded() && $index !== $last) {
                throw new InvalidArgumentException('Only the last tier may be unbounded.');
            }

            if (! $tier->isUnbounded() && $tier->upTo <= $previous) {
                throw new InvalidArgumentException('Tier boundaries have to increase.');
            }

            $previous = $tier->upTo ?? $previous;
        }
    }
}

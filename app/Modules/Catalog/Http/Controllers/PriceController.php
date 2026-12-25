<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Prices arrive in minor units and leave in minor units.
 *
 * `"amount_minor": 11900` and never `"119.00"`: a decimal string on the wire
 * is a float in the next language that parses it.
 */
final class PriceController
{
    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly Currencies $currencies,
        private readonly DatabaseManager $database,
    ) {}

    public function store(Request $request, string $version): JsonResponse
    {
        if (! $this->database->connection()->table('plan_versions')->where('id', $version)->exists()) {
            abort(404);
        }

        $validated = $request->validate([
            'currency' => ['required', 'string', 'size:3'],
            'interval' => ['required', Rule::in(['day', 'week', 'month', 'year'])],
            'interval_count' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'model' => ['required', Rule::enum(PricingModel::class)],
            // Additive (M7.4): whether `amount_minor` already contains the tax. Omitted: exclusive.
            'tax_behavior' => ['sometimes', Rule::enum(TaxBehavior::class)],
            // Tied to the model, not merely "one of the two". `required_without`
            // let a per_unit price arrive with tiers and no amount, and the
            // fallback to zero turned a typo into a free plan — published,
            // frozen, unfixable.
            // A ceiling, because publishing freezes the row: an amount that
            // overflows the money arithmetic would make the plan permanently
            // unbillable with no way to correct it. 10^15 minor units is a
            // billion euros a period.
            'amount_minor' => ['required_if:model,flat,per_unit,package,metered', 'integer', 'min:0', 'max:1000000000000000'],
            'package_size' => ['required_if:model,package', 'prohibited_unless:model,package', 'integer', 'min:1'],
            'meter_key' => ['required_if:model,metered', 'prohibited_unless:model,metered', 'string', 'max:64'],
            'tiers' => [
                'required_if:model,tiered_graduated,tiered_volume',
                'prohibited_unless:model,tiered_graduated,tiered_volume',
                'array',
                'min:1',
                // One request, one transaction, one bounded number of inserts.
                'max:50',
            ],
            'tiers.*.up_to' => ['present', 'nullable', 'integer', 'min:1'],
            'tiers.*.unit_amount_minor' => ['required', 'integer', 'min:0', 'max:1000000000000000'],
            'tiers.*.flat_amount_minor' => ['sometimes', 'integer', 'min:0', 'max:1000000000000000'],
        ]);

        $currency = $this->currencies->get(strtoupper($validated['currency']));
        $model = PricingModel::from($validated['model']);
        $amount = isset($validated['amount_minor'])
            ? Money::of((int) $validated['amount_minor'], $currency)
            : null;

        $definition = match (true) {
            $model->isTiered() => PriceDefinition::tiered($model, $currency, array_map(
                fn (array $tier): Tier => new Tier(
                    upTo: $tier['up_to'] === null ? null : (int) $tier['up_to'],
                    unitAmountMinor: (int) $tier['unit_amount_minor'],
                    flatAmountMinor: (int) ($tier['flat_amount_minor'] ?? 0),
                ),
                $validated['tiers'],
            )),
            $model === PricingModel::Package => PriceDefinition::package(
                $amount ?? Money::zero($currency),
                (int) ($validated['package_size'] ?? 0),
            ),
            $model === PricingModel::Metered => PriceDefinition::metered(
                $amount ?? Money::zero($currency),
                (string) ($validated['meter_key'] ?? ''),
            ),
            $model === PricingModel::PerUnit => PriceDefinition::perUnit($amount ?? Money::zero($currency)),
            default => PriceDefinition::flat($amount ?? Money::zero($currency)),
        };

        $price = $this->catalogue->addPrice(
            planVersionId: $version,
            currency: $currency,
            interval: $validated['interval'],
            model: $model,
            amount: $amount,
            definition: $definition,
            intervalCount: (int) ($validated['interval_count'] ?? 1),
            taxBehavior: TaxBehavior::from($validated['tax_behavior'] ?? TaxBehavior::Exclusive->value),
        );

        return response()->json(['data' => [
            'id' => $price->id,
            'plan_version_id' => $price->planVersionId,
            'currency' => $price->currency,
            'interval' => $price->interval,
            'interval_count' => $price->intervalCount,
            'model' => $model->value,
            'tax_behavior' => $price->taxBehavior->value,
            // `display` rides beside the raw shape, additively (HUMAN-QUEUE
            // #98) — the request's own language, never a value a client
            // parses back.
            'amount' => $price->amount?->toArrayLocalized(MoneyDisplay::requestLocale()),
        ]], 201);
    }
}

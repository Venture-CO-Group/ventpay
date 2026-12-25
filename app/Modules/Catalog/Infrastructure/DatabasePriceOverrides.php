<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\PriceOverrideRef;
use App\Modules\Catalog\Domain\PriceOverrideRefused;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\CountryCode;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Country overrides on PostgreSQL.
 *
 * Refused twice when the version is published, like every other catalogue
 * write: here, with a sentence, and by the freeze trigger for everything that
 * does not come through here.
 */
final class DatabasePriceOverrides implements PriceOverrides
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function set(string $priceId, string $country, Money $amount): PriceOverrideRef
    {
        $country = $this->country($country);
        $price = $this->draftPrice($priceId);

        if (! PricingModel::from((string) $price->model)->isOverridable()) {
            throw PriceOverrideRefused::model((string) $price->model);
        }

        if ($amount->currency->code !== (string) $price->currency) {
            throw PriceOverrideRefused::currency();
        }

        return $this->database->connection()->transaction(function () use ($priceId, $country, $amount): PriceOverrideRef {
            $now = Date::now();

            // Under the price row's lock: two editors setting the same country
            // at once would otherwise race to the unique key, and one of them
            // would get a 500 for doing nothing wrong.
            $this->table('prices')->where('id', $priceId)->lockForUpdate()->first();

            $existing = $this->table('price_country_overrides')
                ->where('price_id', $priceId)
                ->where('country', $country)
                ->first();

            if ($existing === null) {
                $id = (string) Str::uuid();

                $this->table('price_country_overrides')->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'price_id' => $priceId,
                    'country' => $country,
                    'amount_minor' => $amount->amountMinor,
                    'created_by_sub' => $this->actors->actor()->id ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                $id = (string) $existing->id;

                if ((int) $existing->amount_minor === $amount->amountMinor) {
                    // The same statement again is no change and no audit row.
                    return new PriceOverrideRef($id, $priceId, $country, $amount);
                }

                $this->table('price_country_overrides')->where('id', $id)->update([
                    'amount_minor' => $amount->amountMinor,
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record(
                action: 'price_override.set',
                resourceType: 'price_override',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'price_id' => $priceId,
                    'country' => $country,
                    'amount_minor' => $amount->amountMinor,
                    'previous_amount_minor' => $existing === null ? null : (int) $existing->amount_minor,
                ],
            );

            return new PriceOverrideRef($id, $priceId, $country, $amount);
        });
    }

    public function remove(string $priceId, string $country): void
    {
        $country = $this->country($country);
        $this->draftPrice($priceId);

        $this->database->connection()->transaction(function () use ($priceId, $country): void {
            $row = $this->table('price_country_overrides')
                ->where('price_id', $priceId)
                ->where('country', $country)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                return;
            }

            $this->table('price_country_overrides')->where('id', $row->id)->delete();

            $this->audit->record(
                action: 'price_override.removed',
                resourceType: 'price_override',
                resourceId: (string) $row->id,
                actor: $this->actors->actor(),
                changes: ['price_id' => $priceId, 'country' => $country, 'amount_minor' => (int) $row->amount_minor],
            );
        });
    }

    public function forVersion(string $planVersionId): array
    {
        $rows = $this->table('price_country_overrides')
            ->join('prices', 'prices.id', '=', 'price_country_overrides.price_id')
            ->where('prices.plan_version_id', $planVersionId)
            ->orderBy('prices.currency')
            ->orderBy('price_country_overrides.price_id')
            ->orderBy('price_country_overrides.country')
            ->get([
                'price_country_overrides.id', 'price_country_overrides.price_id',
                'price_country_overrides.country', 'price_country_overrides.amount_minor', 'prices.currency',
            ]);

        return $rows->map(fn (object $row): PriceOverrideRef => new PriceOverrideRef(
            (string) $row->id,
            (string) $row->price_id,
            (string) $row->country,
            Money::of((int) $row->amount_minor, $this->currencies->get((string) $row->currency)),
        ))->values()->all();
    }

    private function country(string $input): string
    {
        try {
            return CountryCode::parse($input)->value;
        } catch (InvalidArgumentException) {
            throw PriceOverrideRefused::country($input);
        }
    }

    /**
     * The price row, refused unless its version is still a draft.
     */
    private function draftPrice(string $priceId): object
    {
        $price = $this->table('prices')
            ->join('plan_versions', 'plan_versions.id', '=', 'prices.plan_version_id')
            ->where('prices.id', $priceId)
            ->first(['prices.id', 'prices.model', 'prices.currency', 'prices.plan_version_id', 'plan_versions.published_at']);

        if ($price === null) {
            // Another tenant's price is "no such price" from here, as it is
            // everywhere in the catalogue.
            throw new InvalidArgumentException("No price {$priceId} in this tenant.");
        }

        if ($price->published_at !== null) {
            throw PlanVersionPublished::of((string) $price->plan_version_id);
        }

        return $price;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Support\DecimalAmount;
use App\Modules\Catalog\Domain\Browse\PlanDetail;
use App\Modules\Catalog\Domain\Browse\PlanVersionView;
use App\Modules\Catalog\Domain\Browse\PriceView;
use App\Modules\Catalog\Domain\Browse\TierView;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\DuplicateCatalogEntry;
use App\Modules\Catalog\Domain\PlanVersionNotPublishable;
use App\Modules\Catalog\Domain\PlanVersionPublished;
use App\Modules\Catalog\Domain\PriceOverrideRef;
use App\Modules\Catalog\Domain\PriceOverrideRefused;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\TaxBreakdown;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * The plan wizard (UI v2, U7): product and plan, a draft version, prices,
 * publish — each step one of the catalogue's own contract calls, so the audit,
 * the freeze on publish and every domain rule are the ones `/v1` already has.
 *
 * `finance` and above (the route group). A write is keyed and audited; a
 * refusal comes back to the form as a code in the step's own error bag
 * (`wizard`), which the screen translates.
 *
 * Amounts arrive as decimal text and are parsed here, with the currency's
 * exponent; the screen never turns one into a number.
 */
final class CataloguePlanWizardController
{
    private const INTERVALS = ['day', 'week', 'month', 'year'];

    public function __construct(
        private readonly Catalogue $catalogue,
        private readonly CatalogueBrowse $browse,
        private readonly PriceOverrides $overrides,
        private readonly TaxRates $rates,
        private readonly Currencies $currencies,
        private readonly AdminScope $scope,
    ) {}

    public function create(): Response
    {
        return Inertia::render('CataloguePlanWizard', $this->options() + [
            'plan' => null,
            'version' => null,
            'prices' => [],
        ]);
    }

    /** Step 1: the plan (and its product, by key) and the first draft. */
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validateWithBag('plan', [
            'product_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'plan_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:200'],
        ]);

        try {
            $plan = $this->catalogue->createPlan($data['product_key'], $data['plan_key'], $data['name']);
            $version = $this->catalogue->draftVersion($plan->id);
        } catch (DuplicateCatalogEntry) {
            return back()->withErrors(['wizard' => 'duplicate'], 'plan');
        }

        return redirect(self::setupUrl($plan->id, $version->id));
    }

    /** A further version of an existing plan. */
    public function draft(string $plan): RedirectResponse
    {
        try {
            $version = $this->catalogue->draftVersion($plan);
        } catch (DuplicateCatalogEntry) {
            return back()->withErrors(['wizard' => 'duplicate'], 'plan');
        } catch (InvalidArgumentException) {
            abort(404);
        }

        return redirect(self::setupUrl($plan, $version->id));
    }

    public function setup(string $plan, string $version): Response|RedirectResponse
    {
        [$detail, $view] = $this->find($plan, $version);

        if ($view->isPublished()) {
            return redirect("/admin/catalog/plans/{$plan}");
        }

        $locale = MoneyDisplay::requestLocale();
        $overrides = $this->overrides->forVersion($view->id);

        return Inertia::render('CataloguePlanWizard', $this->options() + [
            'plan' => CatalogueController::summary($detail->plan),
            'version' => ['id' => $view->id, 'version' => $view->version, 'published' => false],
            'prices' => array_map(fn (PriceView $p): array => [
                'id' => $p->id,
                // Whether this price can carry a country's own amount: only a
                // fixed amount can (ADR 0008 3.). The screen offers the step
                // on what the server says, never on a model list of its own.
                'overridable' => $p->model->isOverridable(),
                'currency' => $p->currency,
                'interval' => $p->interval,
                'intervalCount' => $p->intervalCount,
                'model' => $p->model->value,
                'amount' => $p->amount?->displayIn($locale),
                // Gross or net (M7.4), and what the price comes to per country:
                // worked out and formatted here, never on the screen.
                'taxBehavior' => $p->taxBehavior,
                'taxBreakdown' => $this->breakdownOf($p, $overrides, $locale),
                'packageSize' => $p->packageSize,
                'meterKey' => $p->meterKey,
                'tiers' => array_map(fn (TierView $t): array => [
                    'upTo' => $t->upTo,
                    'unitAmount' => $t->unitAmount->displayIn($locale),
                    'flatAmount' => $t->flatAmount->isZero() ? null : $t->flatAmount->displayIn($locale),
                ], $p->tiers),
            ], $view->prices),
            'overrides' => $this->overridesOf($overrides, $locale),
        ]);
    }

    /** Step 2: one price on the draft. Repeatable. */
    public function addPrice(Request $request, string $plan, string $version): RedirectResponse
    {
        $this->find($plan, $version);

        $currency = $this->currencyOf($request->input('currency'));
        $needsAmount = in_array($request->input('model'), ['flat', 'per_unit', 'package', 'metered'], true);
        $amountRule = $this->amountRule($currency);

        $data = $request->validateWithBag('price', [
            'currency' => ['required', 'string', 'size:3', fn (string $a, mixed $v, Closure $fail) => $currency === null ? $fail('unknown_currency') : null],
            'interval' => ['required', Rule::in(self::INTERVALS)],
            'interval_count' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:365'],
            'model' => ['required', Rule::enum(PricingModel::class)],
            // Gross or net (M7.4); omitted means net, as every price was before.
            'tax_behavior' => ['sometimes', 'nullable', Rule::enum(TaxBehavior::class)],
            'amount' => [Rule::requiredIf($needsAmount), 'nullable', 'string', $amountRule],
            'package_size' => ['required_if:model,package', 'prohibited_unless:model,package', 'nullable', 'integer', 'min:1'],
            'meter_key' => ['required_if:model,metered', 'prohibited_unless:model,metered', 'nullable', 'string', 'max:64'],
            'tiers' => ['required_if:model,tiered_graduated,tiered_volume', 'prohibited_unless:model,tiered_graduated,tiered_volume', 'nullable', 'array', 'min:1', 'max:50'],
            'tiers.*.up_to' => ['present', 'nullable', 'integer', 'min:1'],
            'tiers.*.unit_amount' => ['required', 'string', $amountRule],
            'tiers.*.flat_amount' => ['nullable', 'string', $amountRule],
        ]);

        assert($currency !== null);

        $model = PricingModel::from($data['model']);
        $amount = isset($data['amount']) ? Money::of((int) DecimalAmount::toMinor($data['amount'], $currency), $currency) : null;

        try {
            $definition = match (true) {
                $model->isTiered() => PriceDefinition::tiered($model, $currency, array_map(
                    fn (array $tier): Tier => new Tier(
                        upTo: isset($tier['up_to']) ? (int) $tier['up_to'] : null,
                        unitAmountMinor: (int) DecimalAmount::toMinor($tier['unit_amount'], $currency),
                        flatAmountMinor: isset($tier['flat_amount']) ? (int) DecimalAmount::toMinor($tier['flat_amount'], $currency) : 0,
                    ),
                    array_values($data['tiers']),
                )),
                $model === PricingModel::Package => PriceDefinition::package($amount ?? Money::zero($currency), (int) $data['package_size']),
                $model === PricingModel::Metered => PriceDefinition::metered($amount ?? Money::zero($currency), (string) $data['meter_key']),
                $model === PricingModel::PerUnit => PriceDefinition::perUnit($amount ?? Money::zero($currency)),
                default => PriceDefinition::flat($amount ?? Money::zero($currency)),
            };

            $this->catalogue->addPrice(
                planVersionId: $version,
                currency: $currency,
                interval: $data['interval'],
                model: $model,
                amount: $amount,
                definition: $definition,
                intervalCount: (int) ($data['interval_count'] ?? 1),
                taxBehavior: TaxBehavior::tryFrom((string) ($data['tax_behavior'] ?? '')) ?? TaxBehavior::Exclusive,
            );
        } catch (PlanVersionPublished) {
            return back()->withErrors(['wizard' => 'published'], 'price');
        } catch (InvalidArgumentException) {
            // A tier table out of order, a second open tier, a package of
            // nothing: the domain's own invariants, caught at its edge.
            return back()->withErrors(['wizard' => 'invalid'], 'price');
        }

        return back();
    }

    /**
     * Step 2b (M7.3): one country's own amount on one of the draft's prices.
     * Repeatable, and idempotent — the same price and country is the same row.
     *
     * The price is looked up on THIS version first: an id of another version's
     * price is not a thing this step can address, and answering "invalid" for
     * it and for a missing one keeps the two indistinguishable.
     */
    public function setOverride(Request $request, string $plan, string $version): RedirectResponse
    {
        [, $view] = $this->find($plan, $version);

        $price = $this->priceOn($view, $request->input('price_id'));
        $currency = $price === null ? null : $this->currencyOf($price->currency);

        $data = $request->validateWithBag('override', [
            'price_id' => ['required', 'uuid'],
            'country' => ['required', 'string', 'size:2', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    CountryCode::parse((string) $value);
                } catch (InvalidArgumentException) {
                    $fail('unknown_country');
                }
            }],
            'amount' => ['required', 'string', $this->amountRule($currency)],
        ]);

        if ($price === null || $currency === null) {
            return back()->withErrors(['wizard' => 'invalid'], 'override');
        }

        try {
            $this->overrides->set(
                (string) $price->id,
                $data['country'],
                Money::of((int) DecimalAmount::toMinor($data['amount'], $currency), $currency),
            );
        } catch (PlanVersionPublished) {
            return back()->withErrors(['wizard' => 'published'], 'override');
        } catch (PriceOverrideRefused) {
            // A model with no single amount, a currency that is not the
            // price's: the domain's own rules, caught at its edge.
            return back()->withErrors(['wizard' => 'invalid'], 'override');
        }

        return back();
    }

    /** Takes one country's amount off a draft's price. Removing what is not there is not an error. */
    public function removeOverride(Request $request, string $plan, string $version): RedirectResponse
    {
        [, $view] = $this->find($plan, $version);

        $data = $request->validateWithBag('override', [
            'price_id' => ['required', 'uuid'],
            'country' => ['required', 'string', 'size:2'],
        ]);

        $price = $this->priceOn($view, $data['price_id']);

        if ($price === null) {
            return back()->withErrors(['wizard' => 'invalid'], 'override');
        }

        try {
            $this->overrides->remove((string) $price->id, $data['country']);
        } catch (PlanVersionPublished) {
            return back()->withErrors(['wizard' => 'published'], 'override');
        } catch (PriceOverrideRefused) {
            return back()->withErrors(['wizard' => 'invalid'], 'override');
        }

        return back();
    }

    /** Step 3: freeze the version. */
    public function publish(string $plan, string $version): RedirectResponse
    {
        $this->find($plan, $version);

        try {
            $this->catalogue->publish($version);
        } catch (PlanVersionNotPublishable) {
            return back()->withErrors(['wizard' => 'not_publishable'], 'publish');
        } catch (PlanVersionPublished) {
            return back()->withErrors(['wizard' => 'published'], 'publish');
        }

        return redirect("/admin/catalog/plans/{$plan}");
    }

    public static function setupUrl(string $plan, string $version): string
    {
        return "/admin/catalog/plans/{$plan}/versions/{$version}/setup";
    }

    /**
     * The plan and the version, both of THIS tenant and the version of THIS
     * plan — or a 404, the same answer a stranger's id gets.
     *
     * @return array{0: PlanDetail, 1: PlanVersionView}
     */
    private function find(string $plan, string $version): array
    {
        $tenantId = $this->scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $detail = $this->scope->forTenant($tenantId, fn () => $this->browse->plan($plan));

        abort_if($detail === null, 404);

        foreach ($detail->versions as $view) {
            if ($view->id === $version) {
                return [$detail, $view];
            }
        }

        abort(404);
    }

    private function priceOn(PlanVersionView $view, mixed $priceId): ?PriceView
    {
        if (! is_string($priceId)) {
            return null;
        }

        foreach ($view->prices as $price) {
            if ($price->id === $priceId) {
                return $price;
            }
        }

        return null;
    }

    /**
     * What one fixed-amount price comes to in the home country and in each
     * country it has an own amount for: net, tax and gross at that country's
     * standard rate in force today (M7.4). A country with no rate on file gets
     * the row with no figures — never a guessed rate. Tiered and metered prices
     * have no single amount, so no breakdown.
     *
     * @param  list<PriceOverrideRef>  $overrides
     * @return list<array{country: string, rate: ?string, net: ?string, tax: ?string, gross: ?string}>
     */
    private function breakdownOf(PriceView $price, array $overrides, string $locale): array
    {
        if ($price->amount === null || $price->id === null) {
            return [];
        }

        $home = strtoupper((string) Config::get('ventpay.tax.home_country'));
        $amounts = $home === '' ? [] : [$home => $price->amount];

        foreach ($overrides as $override) {
            if ($override->priceId === $price->id) {
                $amounts[$override->country] = $override->amount;
            }
        }

        $today = Date::now()->toDateString();
        $inclusive = $price->taxBehavior === TaxBehavior::Inclusive->value;
        $rows = [];

        foreach ($amounts as $country => $amount) {
            $rate = $this->rates->inForce($country, 'standard', $today);

            if ($rate === null) {
                $rows[] = ['country' => $country, 'rate' => null, 'net' => null, 'tax' => null, 'gross' => null];

                continue;
            }

            $parts = TaxBreakdown::of($amount, $inclusive, $rate->rateBps);

            $rows[] = [
                'country' => $country,
                'rate' => self::percent($rate->rateBps),
                'net' => $parts->net->displayIn($locale),
                'tax' => $parts->tax->displayIn($locale),
                'gross' => $parts->gross->displayIn($locale),
            ];
        }

        return $rows;
    }

    /** Basis points as a percentage in text, on integers: 2700 -> "27", 550 -> "5.5". */
    private static function percent(int $bps): string
    {
        $whole = intdiv($bps, 100);
        $fraction = $bps % 100;

        return $fraction === 0 ? (string) $whole : $whole.'.'.rtrim(str_pad((string) $fraction, 2, '0', STR_PAD_LEFT), '0');
    }

    /**
     * @param  list<PriceOverrideRef>  $overrides
     * @return list<array{priceId: string, country: string, amount: string}>
     */
    private function overridesOf(array $overrides, string $locale): array
    {
        return array_map(fn ($override): array => [
            'priceId' => $override->priceId,
            'country' => $override->country,
            'amount' => $override->amount->displayIn($locale),
        ], $overrides);
    }

    private function currencyOf(mixed $code): ?Currency
    {
        if (! is_string($code)) {
            return null;
        }

        try {
            return $this->currencies->get(strtoupper($code));
        } catch (UnknownCurrency|InvalidArgumentException) {
            return null;
        }
    }

    private function amountRule(?Currency $currency): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($currency): void {
            if ($value === null || $value === '') {
                return;
            }

            // An unknown currency is its own error, on its own field.
            if ($currency !== null && DecimalAmount::toMinor($value, $currency) === null) {
                $fail('invalid_amount');
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function options(): array
    {
        return [
            'currencies' => array_map(
                fn (Currency $c): array => ['code' => $c->code, 'exponent' => $c->exponent],
                $this->currencies->all(),
            ),
            'models' => array_map(fn (PricingModel $m): string => $m->value, PricingModel::cases()),
            'intervals' => self::INTERVALS,
            // The countries a price can be overridden for: the same assigned
            // ISO list the tax decision validates against.
            'countries' => CountryCode::assigned(),
        ];
    }
}

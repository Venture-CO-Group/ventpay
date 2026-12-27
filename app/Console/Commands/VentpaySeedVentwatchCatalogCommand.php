<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * ventWatch's subscription catalogue on the `ventwatch` tenant: five plans,
 * flat, net, in euro only — a price in another currency is a decision, never a
 * conversion.
 *
 * Prices are ventureco.app's (owner decision 2026-12-27). The site quotes a
 * monthly figure "paid yearly", so `year` is twelve times that figure. Starter,
 * Growth and Business are also published with monthly payment (`month`); Civil
 * and Agency are not, so they have no monthly price.
 *
 * The limits are ventWatch spec 22.1, the keys and the encoding are ventWatch's
 * `Billing\Domain\Entitlement`: null is unlimited, 0 is "not in the plan",
 * switches are 0/1, `sources.tier` is 1–4. Every key is set on every plan,
 * because ventWatch reads a missing one as the Civil value.
 *
 * Two values the spec does not give (open with the owner; a change is a new
 * version): Agency's "egyedi" X posts, AI tokens and backfill carry the
 * Business value, the least a higher plan can have; `youtube.units.daily` is
 * not in the spec's plan table and is 0.
 *
 * Idempotent: an existing plan is never changed — it is checked against the
 * terms below and reported when it differs, and the command exits non-zero.
 */
final class VentpaySeedVentwatchCatalogCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:seed-ventwatch-catalog';

    /** @var string */
    protected $description = 'Seed ventWatch\'s plans (Civil/Starter/Growth/Business/Agency, yearly and published monthly, net EUR)';

    private const TENANT = ['slug' => 'ventwatch', 'name' => 'ventWatch', 'timezone' => 'Europe/Budapest', 'default_currency' => 'EUR'];

    private const CURRENCY = 'EUR';

    /**
     * plan key => [name, prices: interval => net amount in cents, features]
     *
     * @var array<string, array{string, array<string, int>, array<string, int|null>}>
     */
    private const PLANS = [
        'civil' => ['Civil', ['year' => 228_000], [
            'topics.max' => 1, 'mentions.monthly' => 2_000, 'sources.tier' => 1, 'social.owned.max' => 1,
            'social.reseller.enabled' => 0, 'x.posts.monthly' => 0, 'ai.tokens.monthly' => 0, 'youtube.units.daily' => 0,
            'digests.daily.max' => 0, 'crisis.enabled' => 0, 'api.enabled' => 0, 'client_accounts.max' => 0,
            'whitelabel.enabled' => 0, 'retention.months' => 6, 'backfill.months' => 0,
        ]],
        'starter' => ['Starter', ['year' => 348_000, 'month' => 34_800], [
            'topics.max' => 3, 'mentions.monthly' => 10_000, 'sources.tier' => 2, 'social.owned.max' => 3,
            'social.reseller.enabled' => 0, 'x.posts.monthly' => 0, 'ai.tokens.monthly' => 100_000, 'youtube.units.daily' => 0,
            'digests.daily.max' => 1, 'crisis.enabled' => 0, 'api.enabled' => 0, 'client_accounts.max' => 0,
            'whitelabel.enabled' => 0, 'retention.months' => 12, 'backfill.months' => 0,
        ]],
        'growth' => ['Growth', ['year' => 468_000, 'month' => 46_800], [
            'topics.max' => 10, 'mentions.monthly' => 50_000, 'sources.tier' => 3, 'social.owned.max' => 10,
            'social.reseller.enabled' => 1, 'x.posts.monthly' => 10_000, 'ai.tokens.monthly' => 1_000_000, 'youtube.units.daily' => 0,
            'digests.daily.max' => 3, 'crisis.enabled' => 1, 'api.enabled' => 1, 'client_accounts.max' => 0,
            'whitelabel.enabled' => 0, 'retention.months' => 24, 'backfill.months' => 3,
        ]],
        'business' => ['Business', ['year' => 708_000, 'month' => 70_800], [
            'topics.max' => 30, 'mentions.monthly' => 250_000, 'sources.tier' => 4, 'social.owned.max' => 30,
            'social.reseller.enabled' => 1, 'x.posts.monthly' => 50_000, 'ai.tokens.monthly' => 5_000_000, 'youtube.units.daily' => 0,
            'digests.daily.max' => 10, 'crisis.enabled' => 1, 'api.enabled' => 1, 'client_accounts.max' => 3,
            'whitelabel.enabled' => 1, 'retention.months' => 36, 'backfill.months' => 12,
        ]],
        'agency' => ['Agency', ['year' => 1_548_000], [
            'topics.max' => 100, 'mentions.monthly' => 1_000_000, 'sources.tier' => 4, 'social.owned.max' => null,
            'social.reseller.enabled' => 1, 'x.posts.monthly' => 50_000, 'ai.tokens.monthly' => 5_000_000, 'youtube.units.daily' => 0,
            'digests.daily.max' => null, 'crisis.enabled' => 1, 'api.enabled' => 1, 'client_accounts.max' => 50,
            'whitelabel.enabled' => 1, 'retention.months' => 36, 'backfill.months' => 12,
        ]],
    ];

    public function handle(Catalogue $catalogue, TenantContext $tenants, Currencies $currencies): int
    {
        $tenant = Tenant::query()->firstOrCreate(['slug' => self::TENANT['slug']], self::TENANT);

        if ($tenant->default_currency !== self::CURRENCY) {
            $this->components->error("Tenant ventwatch exists with default currency {$tenant->default_currency}, not EUR: left untouched.");

            return self::FAILURE;
        }

        // The catalogue is shared by both worlds (owner decision, 2026-10-14);
        // test is simply the one that always exists.
        [$versions, $problems] = $tenants->runFor($tenant->id, function () use ($catalogue, $currencies): array {
            $versions = [];
            $problems = [];

            foreach (self::PLANS as $key => [$name, $prices, $features]) {
                $planId = (string) DB::table('plans')->where('key', $key)->value('id');

                if ($planId === '') {
                    $versions[$key] = DB::transaction(function () use ($catalogue, $currencies, $key, $name, $prices, $features): string {
                        $plan = $catalogue->createPlan('ventwatch', $key, $name);
                        $version = $catalogue->draftVersion($plan->id);
                        $currency = $currencies->get(self::CURRENCY);

                        foreach ($prices as $interval => $amount) {
                            $catalogue->addPrice($version->id, $currency, $interval, PricingModel::Flat, Money::of($amount, $currency));
                        }

                        foreach ($features as $feature => $limit) {
                            $catalogue->setFeature($version->id, $feature, $limit);
                        }

                        return $catalogue->publish($version->id)->id;
                    });
                    $this->components->twoColumnDetail("{$name} ({$key})", 'seeded');

                    continue;
                }

                $problem = $this->differs($catalogue, $planId, $prices, $features);

                if ($problem !== null) {
                    $problems[] = "{$key}: {$problem}";
                    $this->components->twoColumnDetail("{$name} ({$key})", "<fg=red>{$problem}</>");

                    continue;
                }

                $versions[$key] = (string) $catalogue->currentVersion($planId)?->id;
                $this->components->twoColumnDetail("{$name} ({$key})", 'already there');
            }

            return [$versions, $problems];
        }, Mode::Test);

        $this->newLine();
        $this->line("ventPay tenant ventwatch: {$tenant->id}   (ventSSO m2m client tenant_id claim)");

        foreach ($versions as $key => $id) {
            $this->line("plan version {$key}: {$id}");
        }

        if ($problems !== []) {
            $this->components->error('Not as reviewed — left untouched; a change is a new version made in the admin.');

            foreach ($problems as $problem) {
                $this->line($problem);
            }

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Why an existing plan is not the reviewed one, or null when it is.
     *
     * @param  array<string, int>  $prices
     * @param  array<string, int|null>  $features
     */
    private function differs(Catalogue $catalogue, string $planId, array $prices, array $features): ?string
    {
        $version = $catalogue->currentVersion($planId);

        if ($version === null) {
            return 'exists but has no published version (finish or publish it in the admin)';
        }

        foreach ($prices as $interval => $amount) {
            try {
                $price = $catalogue->priceFor($version->id, self::CURRENCY, $interval);
            } catch (InvalidArgumentException) {
                return "its published version has no {$interval} EUR price";
            }

            if ($price->definition->model !== PricingModel::Flat || $price->amount?->amountMinor !== $amount) {
                return "its published version has another {$interval} EUR price than the reviewed one";
            }
        }

        $actual = $catalogue->featuresFor($version->id);
        ksort($actual);
        ksort($features);

        if ($actual !== $features) {
            return 'its published version has other features than the reviewed ones';
        }

        return null;
    }
}

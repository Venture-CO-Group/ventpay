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
 * Vemoa's subscription catalogue (owner decisions 2026-10-23 and 2026-10-26;
 * Vemoa `docs/runbooks/ventpay-golive.md` step 4, `config/billing.php`).
 *
 * Three plans on the `vemoa` tenant, each priced PER CALENDAR (per unit: the
 * subscription's quantity is the workspace's calendar count — Studio too, at
 * the same price), monthly, net, in forints only. Published, and the published
 * version ids printed under the names Vemoa's environment reads them by
 * (`VENTPAY_PLAN_VERSION_*`), with the tenant id ventSSO's m2m client carries
 * as its `tenant_id` claim.
 *
 * Idempotent: an existing plan is never changed (a published version cannot
 * be anyway) — its current published version is checked against the reviewed
 * terms below and its id printed. A plan that differs, or that has no
 * published version, is reported and the command exits non-zero: a price
 * change is a NEW version, made by a person in the admin, not by a rerun.
 *
 * The features are spec 23.2's entitlement names, Vemoa's own: a count is the
 * limit, `null` unlimited; a flag that is on is `null` (in the plan, no limit),
 * off is `0` (not in the plan). Vemoa sells by the plan key; the features are
 * here so ventPay's own answers say the same.
 */
final class VentpaySeedVemoaCatalogCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:seed-vemoa-catalog';

    /** @var string */
    protected $description = 'Seed Vemoa\'s plans (Start/Pro/Studio, per calendar, monthly, net HUF) and print the published version ids';

    private const TENANT = ['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF'];

    /**
     * plan key => [name, Vemoa env key, monthly net price per calendar in HUF (exponent 0), features]
     *
     * @var array<string, array{string, string, int, array<string, int|null>}>
     */
    private const PLANS = [
        'vemoa-start' => ['Start', 'VENTPAY_PLAN_VERSION_START', 4_990, [
            'calendars.max' => null, 'bookings.monthly' => null, 'locations.max' => 1, 'automations.max' => 3,
            'passes.enabled' => null, 'card_on_file.enabled' => null, 'inbox.meta.enabled' => 0,
            'inbox.whatsapp.enabled' => 0, 'custom_domain.enabled' => 0, 'platform_fee_bps' => 0,
        ]],
        'vemoa-pro' => ['Pro', 'VENTPAY_PLAN_VERSION_PRO', 9_990, [
            'calendars.max' => null, 'bookings.monthly' => null, 'locations.max' => 1, 'automations.max' => null,
            'passes.enabled' => null, 'card_on_file.enabled' => null, 'inbox.meta.enabled' => null,
            'inbox.whatsapp.enabled' => null, 'custom_domain.enabled' => 0, 'platform_fee_bps' => 0,
        ]],
        'vemoa-studio' => ['Studio', 'VENTPAY_PLAN_VERSION_STUDIO', 9_990, [
            'calendars.max' => null, 'bookings.monthly' => null, 'locations.max' => null, 'automations.max' => null,
            'passes.enabled' => null, 'card_on_file.enabled' => null, 'inbox.meta.enabled' => null,
            'inbox.whatsapp.enabled' => null, 'custom_domain.enabled' => null, 'platform_fee_bps' => 0,
        ]],
    ];

    public function handle(Catalogue $catalogue, TenantContext $tenants, Currencies $currencies): int
    {
        $tenant = Tenant::query()->firstOrCreate(['slug' => self::TENANT['slug']], self::TENANT);

        if ($tenant->default_currency !== 'HUF') {
            $this->components->error("Tenant vemoa exists with default currency {$tenant->default_currency}, not HUF: left untouched.");

            return self::FAILURE;
        }

        // The catalogue is shared by both worlds (owner decision, 2026-10-14);
        // test is simply the one that always exists.
        // env key => published version id, and what is not as reviewed.
        [$versions, $problems] = $tenants->runFor($tenant->id, function () use ($catalogue, $currencies): array {
            $versions = [];
            $problems = [];

            foreach (self::PLANS as $key => [$name, $envKey, $amount, $features]) {
                $planId = (string) DB::table('plans')->where('key', $key)->value('id');

                if ($planId === '') {
                    $versions[$envKey] = DB::transaction(function () use ($catalogue, $currencies, $key, $name, $amount, $features): string {
                        $plan = $catalogue->createPlan('vemoa', $key, $name);
                        $version = $catalogue->draftVersion($plan->id);
                        $huf = $currencies->get('HUF');
                        $catalogue->addPrice($version->id, $huf, 'month', PricingModel::PerUnit, Money::of($amount, $huf));

                        foreach ($features as $feature => $limit) {
                            $catalogue->setFeature($version->id, $feature, $limit);
                        }

                        return $catalogue->publish($version->id)->id;
                    });
                    $this->components->twoColumnDetail("{$name} ({$key})", 'seeded');

                    continue;
                }

                $problem = $this->differs($catalogue, $planId, $amount, $features);

                if ($problem !== null) {
                    $problems[] = "{$key}: {$problem}";
                    $this->components->twoColumnDetail("{$name} ({$key})", "<fg=red>{$problem}</>");

                    continue;
                }

                $versions[$envKey] = (string) $catalogue->currentVersion($planId)?->id;
                $this->components->twoColumnDetail("{$name} ({$key})", 'already there');
            }

            return [$versions, $problems];
        }, Mode::Test);

        $this->newLine();
        $this->line("ventPay tenant vemoa: {$tenant->id}   (ventSSO m2m client --tenant-id)");

        foreach ($versions as $envKey => $id) {
            $this->line("{$envKey}={$id}");
        }

        if ($problems !== []) {
            $this->components->error('Not as reviewed — left untouched; a price change is a new version made in the admin: '.implode('; ', $problems));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * Why an existing plan is not the reviewed one, or null when it is.
     */
    /**
     * @param  array<string, int|null>  $features
     */
    private function differs(Catalogue $catalogue, string $planId, int $amount, array $features): ?string
    {
        $version = $catalogue->currentVersion($planId);

        if ($version === null) {
            return 'exists but has no published version (finish or publish it in the admin)';
        }

        try {
            $price = $catalogue->priceFor($version->id, 'HUF', 'month');
        } catch (InvalidArgumentException) {
            return 'its published version has no monthly HUF price';
        }

        if ($price->definition->model !== PricingModel::PerUnit || $price->amount?->amountMinor !== $amount) {
            return sprintf(
                'its published version is %s %s HUF, the reviewed terms are per_unit %d HUF',
                $price->definition->model->value,
                $price->amount->amountMinor ?? '-',
                $amount,
            );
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

<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Browse\PlanVersionView;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\CatalogueBrowse;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What ventHub sells (owner decision 2026-12-27: the prices on ventureco.app are
 * confirmed): the ventSuite packages and the single apps, on the `venthub`
 * tenant, net, in euro only — a price in another currency is a decision, never
 * a conversion.
 *
 * One published version per plan with two prices: `month`, and `year` = twelve
 * times the landing's "per month, paid yearly" price. The product key is
 * ventHub's catalogue key, because that is what `/v1/customers/{}/licences`
 * answers with and what ventSSO maps to a client. Per-person, per-site and
 * per-domain plans are per unit: the subscription's quantity is the count.
 *
 * Not here, on purpose: ventSign's packs (one-time, not a subscription), the
 * free plans (nothing to bill), extra people/brands and the 15 % set discount
 * (not modelled yet), ventWatch's NGO and agency plans (agreed by hand).
 *
 * Idempotent: an existing plan is never changed — it is checked against the
 * terms below and reported when it differs, and the command exits non-zero. A
 * price change is a NEW version, made by a person in the admin.
 *
 * `--revise-limits`: for a plan whose prices are exactly the reviewed ones and
 * only the limits differ, a new version with the same prices and the reviewed
 * limits is published. The published version is not touched and its
 * subscriptions stay on it; the version ids ventHub sells change. All or
 * nothing: one refused plan and nothing is written. A plan with an unpublished
 * draft newer than its current version is refused too. `--only=PRODUCT` narrows
 * the run to one product; no other plan is judged, written or listed, so it
 * prints no BILLING_PLANS_JSON.
 */
final class VentpaySeedVenthubCatalogCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:seed-venthub-catalog
        {--json : Print only the BILLING_PLANS_JSON value for ventHub}
        {--revise-limits : Publish a new version where only the limits differ from the reviewed ones}
        {--only= : With --revise-limits: judge and revise this ONE product, e.g. ventcookie}
        {--dry-run : List what would be written and write nothing}';

    /** @var string */
    protected $description = 'Seed ventHub\'s plans (ventSuite and the single apps, monthly and yearly, net EUR) and print BILLING_PLANS_JSON';

    private const TENANT = 'venthub';

    private const CURRENCY = 'EUR';

    private const OTHER_LIMITS = 'other limits';

    /**
     * product key => tier => [name, unit (null: one flat fee), € a month paid yearly, € a month paid monthly, limits]
     *
     * @var array<string, array<string, array{string, string|null, int, int, array<string, int|null>}>>
     */
    private const PLANS = [
        'ventsuite' => [
            'start' => ['Start', null, 219, 263, ['people.max' => 3, 'signatures.monthly' => 25]],
            'team' => ['Team', null, 449, 539, ['people.max' => 10, 'signatures.monthly' => 100]],
            'business' => ['Business', null, 999, 1199, ['people.max' => 25, 'signatures.monthly' => 500]],
        ],
        'ventpost' => [
            'solo' => ['Solo', null, 39, 47, ['brands.max' => 1, 'channels.max' => 8, 'people.max' => 1, 'ai_drafts.monthly' => 30]],
            'team' => ['Team', null, 59, 71, ['brands.max' => 3, 'channels.max' => 24, 'people.max' => 3, 'ai_drafts.monthly' => 150]],
            'agency' => ['Agency', null, 109, 131, ['brands.max' => 10, 'channels.max' => 80, 'people.max' => 10, 'ai_drafts.monthly' => 500]],
        ],
        'ventmail' => [
            'starter' => ['Starter', null, 19, 23, ['contacts.max' => 1_000, 'emails.monthly' => 10_000, 'domains.max' => 1]],
            'growth' => ['Growth', null, 69, 83, ['contacts.max' => 5_000, 'emails.monthly' => 50_000, 'domains.max' => 5]],
            'scale' => ['Scale', null, 119, 143, ['contacts.max' => 10_000, 'emails.monthly' => 100_000, 'domains.max' => null]],
        ],
        'venturl' => [
            'starter' => ['Starter', null, 8, 10, ['links.monthly' => 500, 'qr_codes.monthly' => 50, 'domains.max' => 1]],
            'growth' => ['Growth', null, 29, 35, ['links.monthly' => 3_000, 'qr_codes.monthly' => 500, 'domains.max' => 3]],
            'business' => ['Business', null, 89, 107, ['links.monthly' => 20_000, 'qr_codes.monthly' => 5_000, 'domains.max' => 10]],
        ],
        // The keys are ventWatch's `Billing\Domain\Entitlement`; all of them, since it
        // reads an absent one as its free value. Switches are 0/1.
        'ventwatch' => [
            'starter' => ['Starter', null, 290, 348, [
                'topics.max' => 3,
                'mentions.monthly' => 10_000,
                'sources.tier' => 2,
                'social.owned.max' => 3,
                'social.reseller.enabled' => 0,
                'x.posts.monthly' => 0,
                'ai.tokens.monthly' => 100_000,
                'youtube.units.daily' => 100,
                'digests.daily.max' => 1,
                'crisis.enabled' => 0,
                'api.enabled' => 0,
                'client_accounts.max' => 0,
                'whitelabel.enabled' => 0,
                'retention.months' => 12,
                'backfill.months' => 0,
            ]],
            'growth' => ['Growth', null, 390, 468, [
                'topics.max' => 10,
                'mentions.monthly' => 50_000,
                'sources.tier' => 3,
                'social.owned.max' => 10,
                'social.reseller.enabled' => 1,
                'x.posts.monthly' => 10_000,
                'ai.tokens.monthly' => 1_000_000,
                'youtube.units.daily' => 300,
                'digests.daily.max' => 3,
                'crisis.enabled' => 1,
                'api.enabled' => 1,
                'client_accounts.max' => 0,
                'whitelabel.enabled' => 0,
                'retention.months' => 24,
                'backfill.months' => 3,
            ]],
            'business' => ['Business', null, 590, 708, [
                'topics.max' => 30,
                'mentions.monthly' => 250_000,
                'sources.tier' => 4,
                'social.owned.max' => 30,
                'social.reseller.enabled' => 1,
                'x.posts.monthly' => 50_000,
                'ai.tokens.monthly' => 5_000_000,
                'youtube.units.daily' => 1_000,
                'digests.daily.max' => 10,
                'crisis.enabled' => 1,
                'api.enabled' => 1,
                'client_accounts.max' => 3,
                'whitelabel.enabled' => 1,
                'retention.months' => 36,
                'backfill.months' => 12,
            ]],
        ],
        'ventstudio' => [
            'site' => ['Site', 'site', 29, 35, ['storage_gb.per_unit' => 10]],
            'business' => ['Business', 'site', 49, 59, ['storage_gb.per_unit' => 50, 'editors.per_unit' => 5]],
            'shop' => ['Shop', 'site', 59, 71, ['storage_gb.per_unit' => 100, 'editors.per_unit' => 5]],
        ],
        // ventCookie enforces `sites.max` and `scans.monthly`, and reads an absent key as 0. Sites are unlimited here:
        // the paid quantity is the number of domains.
        'ventcookie' => [
            'basic' => ['Basic', 'domain', 8, 10, ['page_views.per_unit_monthly' => 100_000, 'scan_pages.max' => 600, 'sites.max' => null, 'scans.monthly' => 30]],
            'pro' => ['Pro', 'domain', 19, 23, ['page_views.per_unit_monthly' => 300_000, 'scan_pages.max' => 4_000, 'sites.max' => null, 'scans.monthly' => 100]],
            'ultimate' => ['Ultimate', 'domain', 39, 47, ['page_views.per_unit_monthly' => null, 'scan_pages.max' => 8_000, 'sites.max' => null, 'scans.monthly' => 300]],
        ],
        'venttask' => [
            'team' => ['Team', 'person', 6, 8, ['projects.max' => null, 'guests.max' => 10, 'storage_gb.per_unit' => 10]],
            'business' => ['Business', 'person', 11, 14, ['projects.max' => null, 'guests.max' => null, 'storage_gb.per_unit' => 50]],
        ],
        'ventdocs' => [
            'personal' => ['Personal', null, 6, 8, ['people.max' => 1]],
            'team' => ['Team', 'person', 9, 11, []],
            'business' => ['Business', 'person', 11, 14, []],
        ],
        'ventvault' => [
            'personal' => ['Personal', null, 3, 4, ['people.max' => 1, 'storage_gb.max' => 200]],
            'team' => ['Team', 'person', 5, 6, ['storage_gb.per_unit' => 200]],
            'business' => ['Business', 'person', 9, 11, ['storage_gb.per_unit' => 500]],
        ],
        'ventpass' => [
            'personal' => ['Personal', null, 3, 4, ['people.max' => 1, 'storage_gb.max' => 1]],
            'team' => ['Team', 'person', 5, 6, ['people.max' => 50]],
            'business' => ['Business', 'person', 9, 11, []],
        ],
    ];

    public function handle(Catalogue $catalogue, TenantContext $tenants, Currencies $currencies): int
    {
        // Never created here: ventHub's and ventSSO's service clients are already bound to this tenant's id, and a
        // second `venthub` would be a catalogue nobody sells from.
        $tenant = Tenant::query()->where('slug', self::TENANT)->first();

        if ($tenant === null) {
            $this->components->error('There is no venthub tenant.');

            return self::FAILURE;
        }

        $revise = (bool) $this->option('revise-limits');
        $dryRun = (bool) $this->option('dry-run');
        $only = $this->option('only');

        if ($only !== null && (! $revise || ! array_key_exists((string) $only, self::PLANS))) {
            $this->components->error('--only needs --revise-limits and the key of a product sold here.');

            return self::FAILURE;
        }

        $catalog = self::catalog($only === null ? null : (string) $only);

        // The catalogue is shared by both worlds (owner decision, 2026-10-14); test is the one that always exists.
        // One transaction: a run that stops half way leaves no half-seeded or half-revised catalogue.
        [$rows, $problems, $changes] = $tenants->runFor($tenant->id, fn (): array => DB::transaction(function () use ($catalogue, $currencies, $revise, $dryRun, $catalog): array {
            $eur = $currencies->get(self::CURRENCY);
            $rows = [];
            $problems = [];
            $pending = [];

            if ($revise) {
                $this->lockPlans();
            }

            // Everything is judged before anything is written.
            foreach ($catalog as $product => $plans) {
                foreach ($plans as $tier => $terms) {
                    $planId = $this->planId($product, $tier);
                    $problem = $planId === null ? null : $this->differs($catalogue, $planId, $terms);

                    if ($problem === self::OTHER_LIMITS && $revise) {
                        $problem = $this->unrevisable((string) $planId);
                        $pending["{$product}/{$tier}"] = $problem === null;
                    }

                    if ($problem !== null) {
                        $problems[] = "{$product}/{$tier}: {$problem}";
                    }
                }
            }

            // Without the option a plan that differs is left alone and the others are still seeded, as before; with
            // it, one refusal stops the whole run.
            if ($dryRun || ($revise && $problems !== [])) {
                return [[], $problems, $this->planned($catalogue, $catalog, $pending)];
            }

            $changes = [];

            foreach ($catalog as $product => $plans) {
                foreach ($plans as $tier => $terms) {
                    $name = "{$product}/{$tier}";
                    $planId = $this->planId($product, $tier);

                    if ($pending[$name] ?? false) {
                        $version = $catalogue->draftVersion((string) $planId);
                        $versionId = $this->fill($catalogue, $eur, $version->id, $terms);
                        $changes[] = "{$name}: new version {$version->version} ({$versionId})";
                    } elseif ($planId === null) {
                        $versionId = $this->fill($catalogue, $eur, $catalogue->draftVersion($catalogue->createPlan($product, $tier, $terms[0])->id)->id, $terms);
                    } elseif ($this->differs($catalogue, $planId, $terms) === null) {
                        $versionId = (string) $catalogue->currentVersion($planId)?->id;
                    } else {
                        continue;
                    }

                    foreach (['year', 'month'] as $interval) {
                        $rows[] = ['id' => $versionId, 'app' => $product, 'tier' => $tier, 'label' => $terms[0], 'currency' => self::CURRENCY, 'interval' => $interval]
                            + ($terms[1] === null ? [] : ['unit' => $terms[1]]);
                    }
                }
            }

            return [$rows, $problems, $changes];
        }), Mode::Test);

        if ($dryRun) {
            foreach ($changes as $change) {
                $this->output->writeln($change, 32); // OUTPUT_RAW
            }

            $this->components->info('Dry run: nothing was written.');
        }

        if ($problems !== []) {
            // Nothing to paste: a list with holes would quietly stop selling a plan.
            $this->components->error('Not as reviewed, left untouched; a price change is a new version made in the admin: '.implode('; ', $problems));

            if ($dryRun && $revise) {
                $this->output->writeln('The real run would write nothing.');
            }

            return self::FAILURE;
        }

        if ($dryRun) {
            return self::SUCCESS;
        }

        if ($only !== null) {
            foreach ($changes as $change) {
                $this->output->writeln($change, 32);
            }

            // One product is not ventHub's list; pasting it would stop selling the rest.
            $this->components->info($changes === [] ? 'Nothing to revise.' : 'New version ids: put them in ventHub\'s BILLING_PLANS_JSON and in the app\'s own checkout (ventCookie: VENTPAY_PLAN_*_VERSION_ID).');

            return self::SUCCESS;
        }

        $json = json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        if ((bool) $this->option('json')) {
            $this->output->writeln($json, 32); // OUTPUT_RAW: a label is never read as console markup

            return self::SUCCESS;
        }

        if ($changes !== []) {
            foreach ($changes as $change) {
                $this->output->writeln($change, 32);
            }

            $this->components->warn('New version ids. Replace ventHub\'s BILLING_PLANS_JSON with the line below: until then it sells the old versions. An app with its own checkout (ventCookie: VENTPAY_PLAN_*_VERSION_ID) needs the new ids too.');
        }

        $this->components->info(sprintf('%d plans ready on tenant venthub (%s).', intdiv(count($rows), 2), $tenant->id));
        $this->output->writeln('BILLING_PLANS_JSON='.$json, 32);

        return self::SUCCESS;
    }

    /**
     * Every product, or the one named by `--only`.
     *
     * @return array<string, array<string, array{string, string|null, int, int, array<string, int|null>}>>
     */
    private static function catalog(?string $only): array
    {
        return $only === null ? self::PLANS : [$only => self::PLANS[$only]];
    }

    /**
     * What a run would write, plan by plan.
     *
     * @param  array<string, array<string, array{string, string|null, int, int, array<string, int|null>}>>  $catalog
     * @param  array<string, bool>  $pending  "product/tier" => whether it may be revised
     * @return list<string>
     */
    private function planned(Catalogue $catalogue, array $catalog, array $pending): array
    {
        $lines = [];

        foreach ($catalog as $product => $plans) {
            foreach ($plans as $tier => $terms) {
                $name = "{$product}/{$tier}";
                $planId = $this->planId($product, $tier);

                if ($planId === null) {
                    $lines[] = "{$name}: would create";
                } elseif ($pending[$name] ?? false) {
                    $old = $catalogue->featuresFor((string) $catalogue->currentVersion($planId)?->id);
                    $diff = [];

                    foreach (array_keys($old + $terms[4]) as $key) {
                        $was = array_key_exists($key, $old) ? $old[$key] ?? 'unlimited' : 'none';
                        $will = array_key_exists($key, $terms[4]) ? $terms[4][$key] ?? 'unlimited' : 'none';

                        if ($was !== $will) {
                            $diff[] = "{$key}: {$was} -> {$will}";
                        }
                    }

                    $lines[] = "{$name}: would publish a new version (".implode(', ', $diff).')';
                }
            }
        }

        return $lines;
    }

    /**
     * Held until the transaction ends, in one order so that two runs cannot deadlock: a draft made in the admin
     * meanwhile waits for its plan row (its foreign key), so what was judged is what gets written over.
     */
    private function lockPlans(): void
    {
        DB::table('plans')
            ->whereIn('product_id', DB::table('products')->whereIn('key', array_keys(self::PLANS))->select('id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /** Why a plan whose limits differ may not get a new version, or null when it may. */
    private function unrevisable(string $planId): ?string
    {
        $draft = app(CatalogueBrowse::class)->plan($planId)?->plan->draftVersion;

        if ($draft !== null) {
            // Publishing over it would silently undo, say, a price change waiting in the admin.
            return "an unpublished draft (version {$draft}) is waiting";
        }

        return $this->holdsMore($planId) ? 'prices beyond the reviewed ones' : null;
    }

    /**
     * Whether the current version carries anything a new one built from the terms below would lose: a further
     * price (another currency or interval), a country price or a price that includes its tax.
     */
    private function holdsMore(string $planId): bool
    {
        $current = app(Catalogue::class)->currentVersion($planId)?->id;
        $versions = app(CatalogueBrowse::class)->plan($planId)->versions ?? [];
        $view = collect($versions)->first(fn (PlanVersionView $version): bool => $version->id === $current);

        if ($view === null || count($view->prices) !== 2 || app(PriceOverrides::class)->forVersion($view->id) !== []) {
            return true;
        }

        foreach ($view->prices as $price) {
            if ($price->currency !== self::CURRENCY || $price->intervalCount !== 1 || $price->taxBehavior !== TaxBehavior::Exclusive->value) {
                return true;
            }
        }

        return false;
    }

    private function planId(string $product, string $tier): ?string
    {
        $id = DB::table('plans')->join('products', 'products.id', '=', 'plans.product_id')
            ->where('products.key', $product)->where('plans.key', $tier)->value('plans.id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The reviewed prices and limits on a draft, published.
     *
     * @param  array{string, string|null, int, int, array<string, int|null>}  $terms
     */
    private function fill(Catalogue $catalogue, Currency $eur, string $versionId, array $terms): string
    {
        foreach (self::prices($terms) as $interval => $minor) {
            $catalogue->addPrice($versionId, $eur, $interval, self::model($terms), Money::of($minor, $eur));
        }

        foreach ($terms[4] as $feature => $limit) {
            $catalogue->setFeature($versionId, $feature, $limit);
        }

        return $catalogue->publish($versionId)->id;
    }

    /**
     * Why an existing plan is not the reviewed one, or null when it is.
     *
     * @param  array{string, string|null, int, int, array<string, int|null>}  $terms
     */
    private function differs(Catalogue $catalogue, string $planId, array $terms): ?string
    {
        $version = $catalogue->currentVersion($planId);

        if ($version === null) {
            return 'exists but has no published version';
        }

        foreach (self::prices($terms) as $interval => $minor) {
            try {
                $price = $catalogue->priceFor($version->id, self::CURRENCY, $interval);
            } catch (InvalidArgumentException) {
                return "no {$interval} EUR price";
            }

            if ($price->definition->model !== self::model($terms) || $price->amount?->amountMinor !== $minor) {
                return "another {$interval} price";
            }
        }

        $features = $catalogue->featuresFor($version->id);
        $reviewed = $terms[4];
        ksort($features);
        ksort($reviewed);

        return $features === $reviewed ? null : self::OTHER_LIMITS;
    }

    /**
     * @param  array{string, string|null, int, int, array<string, int|null>}  $terms
     * @return array{month: int, year: int} in cents
     */
    private static function prices(array $terms): array
    {
        return ['month' => $terms[3] * 100, 'year' => $terms[2] * 12 * 100];
    }

    /**
     * @param  array{string, string|null, int, int, array<string, int|null>}  $terms
     */
    private static function model(array $terms): PricingModel
    {
        return $terms[1] === null ? PricingModel::Flat : PricingModel::PerUnit;
    }
}

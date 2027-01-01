<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Catalog\Domain\TokenPackageRejected;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * The token packages ventHub sells (M6.11, M6.13; HUMAN-QUEUE #193): ventSign's
 * signature packs at ventureco.app's prices, and ventStudio's AI credits at
 * PROPOSED prices. On the `venthub` tenant, net, in euro — beside the
 * subscriptions of `ventpay:seed-venthub-catalog`.
 *
 * A package is frozen once published, so running this IS the decision on the
 * prices: the product is named every time, and `--dry-run` shows what it would
 * do. All of a product's packages are published, or none.
 *
 * Idempotent: an existing package is never changed — it is checked against the
 * terms below and reported when it differs, and then nothing is written. Another
 * price is another package, made by a person in the admin.
 */
final class VentpaySeedVenthubTokenPackagesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:seed-venthub-token-packages
        {product : ventsign or ventstudio}
        {--dry-run : Show what would be created; write nothing}';

    /** @var string */
    protected $description = 'Seed ventHub\'s token packages: ventSign signature packs and ventStudio AI credits (net EUR)';

    private const TENANT = 'venthub';

    private const RATE_KIND = 'standard';

    /**
     * product => package key => [name, tokens, days until they expire (null: never), price in euro cents]
     *
     * @var array<string, array<string, array{string, int, int|null, int}>>
     */
    private const PACKAGES = [
        'ventsign' => [
            'signatures_25' => ['25 signatures', 25, null, 600],
            'signatures_100' => ['100 signatures', 100, null, 1_900],
            'signatures_500' => ['500 signatures', 500, null, 4_900],
        ],
        'ventstudio' => [
            'ai_credits_500' => ['500 AI credits', 500, 365, 900],
            'ai_credits_2500' => ['2,500 AI credits', 2_500, 365, 3_900],
            'ai_credits_10000' => ['10,000 AI credits', 10_000, 365, 12_900],
        ],
    ];

    public function handle(TokenPackages $packages, TenantContext $tenants, Currencies $currencies): int
    {
        $product = (string) $this->argument('product');

        if (! array_key_exists($product, self::PACKAGES)) {
            $this->components->error('Unknown product; it is one of: '.implode(', ', array_keys(self::PACKAGES)).'.');

            return self::FAILURE;
        }

        $tenant = Tenant::query()->where('slug', self::TENANT)->first();

        if ($tenant === null) {
            $this->components->error('There is no venthub tenant.');

            return self::FAILURE;
        }

        // The catalogue is shared by both worlds; test is the one that always exists.
        return $tenants->runFor($tenant->id, fn (): int => $this->seed($packages, $currencies->get('EUR'), [$product => self::PACKAGES[$product]]), Mode::Test);
    }

    /** @param array<string, array<string, array{string, int, int|null, int}>> $wanted */
    private function seed(TokenPackages $packages, Currency $eur, array $wanted): int
    {
        $existing = $this->existing($packages);
        $problems = [];
        $plan = [];

        foreach ($wanted as $product => $terms) {
            foreach ($terms as $key => $term) {
                $found = $existing["{$product}/{$key}"] ?? null;

                // A draft with these very terms, name included, is published.
                $action = $found === null ? 'create' : ($found->publishedAt === null ? 'publish' : 'ready');
                $problem = $found === null ? null : $this->differs($found, $term, $eur);

                if ($problem !== null) {
                    $problems[] = "{$product}/{$key}: {$problem}";
                }

                $plan[] = [$product, $key, $term, $found, $action];
            }
        }

        if ($problems !== []) {
            $this->components->error('Not as reviewed, nothing was written; another price is another package made in the admin: '.implode('; ', $problems));

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');

        if (! $dry) {
            try {
                DB::transaction(function () use ($packages, $plan, $eur): void {
                    foreach ($plan as [$product, $key, [$name, $tokens, $days, $cents], $found, $action]) {
                        if ($action !== 'ready') {
                            $found ??= $packages->create($product, $key, $name, $tokens, $days, self::RATE_KIND, Money::of($cents, $eur));
                            $packages->publish($found->id);
                        }
                    }
                });
            } catch (TokenPackageRejected $e) {
                $this->components->error('Nothing was written: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        foreach ($plan as [$product, $key, [, $tokens, $days, $cents], , $action]) {
            $price = Money::of($cents, $eur);

            $this->components->twoColumnDetail(
                "{$product}/{$key}: {$tokens} tokens, {$price->formatted()} net, ".($days === null ? 'never expire' : "expire after {$days} days"),
                $action === 'ready' ? 'on record' : ($dry ? "would {$action}" : 'published'),
            );
        }

        return self::SUCCESS;
    }

    /** @return array<string, TokenPackageRef> by `product/key` */
    private function existing(TokenPackages $packages): array
    {
        $found = [];
        $cursor = null;

        do {
            $page = $packages->browse($cursor, 100);

            foreach ($page->packages as $package) {
                $found["{$package->productKey}/{$package->key}"] = $package;
            }

            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $found;
    }

    /**
     * Why an existing package is not the reviewed one, or null when it is.
     *
     * @param  array{string, int, int|null, int}  $term
     */
    private function differs(TokenPackageRef $found, array $term, Currency $eur): ?string
    {
        return match (true) {
            $found->name !== $term[0] => 'another name',
            $found->tokenCount !== $term[1] => 'another token count',
            $found->expiresAfterDays !== $term[2] => 'another expiry',
            $found->taxRateKind !== self::RATE_KIND => 'another tax rate kind',
            ! $found->price->equals(Money::of($term[3], $eur)) => 'another price',
            ! $found->active => 'taken off sale',
            default => null,
        };
    }
}

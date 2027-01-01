<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackagePage;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Catalog\Domain\TokenPackageRejected;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Support\Http\CursorPage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Token packages on PostgreSQL (M6.4b PR 2).
 *
 * The rules that matter — one tax rate kind per product, one price per
 * package, a published package frozen — are the database's; see the migration. What is
 * here is the sentence a caller gets instead of a constraint name.
 */
final class DatabaseTokenPackages implements TokenPackages
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Currencies $currencies,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function create(
        string $productKey,
        string $key,
        string $name,
        int $tokenCount,
        ?int $expiresAfterDays,
        string $taxRateKind,
        Money $price,
    ): TokenPackageRef {
        if (! in_array($price->currency->code, self::CURRENCIES, true)) {
            throw TokenPackageRejected::currencyNotSold($price->currency->code);
        }

        if (! in_array($taxRateKind, self::RATE_KINDS, true)) {
            throw new InvalidArgumentException("'{$taxRateKind}' is not a tax rate kind.");
        }

        if ($tokenCount <= 0 || ($expiresAfterDays !== null && $expiresAfterDays <= 0) || $price->amountMinor <= 0) {
            throw new InvalidArgumentException('A token package needs a positive count, a positive lifetime if any, and a positive price.');
        }

        $tenantId = $this->tenants->id();

        return $this->database->connection()->transaction(function () use (
            $tenantId, $productKey, $key, $name, $tokenCount, $expiresAfterDays, $taxRateKind, $price
        ): TokenPackageRef {
            $now = Date::now();

            // Insert-or-ignore, then lock: two first packages of a new product
            // racing must not turn into a unique violation reported as a
            // duplicate package.
            $this->table('products')->insertOrIgnore([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'key' => $productKey,
                'name' => Str::headline($productKey),
                'active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            /** @var object{id: string, token_tax_rate_kind: string|null} $product */
            $product = $this->table('products')->where('key', $productKey)->lockForUpdate()->first(['id', 'token_tax_rate_kind']);

            if ($product->token_tax_rate_kind === null) {
                $this->table('products')->where('id', $product->id)->update(['token_tax_rate_kind' => $taxRateKind, 'updated_at' => $now]);
            } elseif ($product->token_tax_rate_kind !== $taxRateKind) {
                throw TokenPackageRejected::mixedRateKind($productKey, $product->token_tax_rate_kind, $taxRateKind);
            }

            $id = (string) Str::uuid();

            try {
                // A savepoint, so a duplicate key leaves the product row as it
                // was and the error is the caller's to read.
                $this->database->connection()->transaction(function () use ($id, $tenantId, $product, $key, $name, $tokenCount, $expiresAfterDays, $taxRateKind, $now): void {
                    $this->table('token_packages')->insert([
                        'id' => $id,
                        'tenant_id' => $tenantId,
                        'product_id' => $product->id,
                        'key' => $key,
                        'name' => $name,
                        'token_count' => $tokenCount,
                        'expires_after_days' => $expiresAfterDays,
                        'tax_rate_kind' => $taxRateKind,
                        'active' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                });
            } catch (UniqueConstraintViolationException) {
                throw TokenPackageRejected::duplicate($key);
            }

            $this->table('token_package_prices')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'token_package_id' => $id,
                'currency' => $price->currency->code,
                'amount_minor' => $price->amountMinor,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'token_package.created',
                resourceType: 'token_package',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'product_key' => $productKey,
                    'key' => $key,
                    'token_count' => $tokenCount,
                    'expires_after_days' => $expiresAfterDays,
                    'tax_rate_kind' => $taxRateKind,
                    'price' => ['amount_minor' => $price->amountMinor, 'currency' => $price->currency->code],
                ],
            );

            return $this->package($id);
        });
    }

    public function publish(string $packageId): TokenPackageRef
    {
        return $this->database->connection()->transaction(function () use ($packageId): TokenPackageRef {
            $row = $this->lockedRow($packageId);

            if ($row->published_at !== null) {
                throw TokenPackageRejected::published($packageId);
            }

            $this->table('token_packages')->where('id', $packageId)->update(['published_at' => Date::now(), 'updated_at' => Date::now()]);

            $this->audit->record(
                action: 'token_package.published',
                resourceType: 'token_package',
                resourceId: $packageId,
                actor: $this->actors->actor(),
            );

            return $this->package($packageId);
        });
    }

    public function deactivate(string $packageId): TokenPackageRef
    {
        return $this->database->connection()->transaction(function () use ($packageId): TokenPackageRef {
            $row = $this->lockedRow($packageId);

            if ((bool) $row->active) {
                $this->table('token_packages')->where('id', $packageId)->update(['active' => false, 'updated_at' => Date::now()]);

                $this->audit->record(
                    action: 'token_package.deactivated',
                    resourceType: 'token_package',
                    resourceId: $packageId,
                    actor: $this->actors->actor(),
                );
            }

            return $this->package($packageId);
        });
    }

    public function discard(string $packageId): void
    {
        $this->database->connection()->transaction(function () use ($packageId): void {
            $row = $this->lockedRow($packageId);

            if ($row->published_at !== null) {
                throw TokenPackageRejected::published($packageId);
            }

            $productId = (string) $row->product_id;

            // The product first, so a concurrent create of the same product
            // waits here rather than racing the release below.
            $this->table('products')->where('id', $productId)->lockForUpdate()->first(['id']);

            $this->table('token_packages')->where('id', $packageId)->delete();

            $released = ! $this->table('token_packages')->where('product_id', $productId)->exists();

            if ($released) {
                $this->table('products')->where('id', $productId)->update(['token_tax_rate_kind' => null, 'updated_at' => Date::now()]);
            }

            $this->audit->record(
                action: 'token_package.discarded',
                resourceType: 'token_package',
                resourceId: $packageId,
                actor: $this->actors->actor(),
                changes: ['product_tax_rate_kind_released' => $released],
            );
        });
    }

    public function package(string $packageId): TokenPackageRef
    {
        return $this->packages([$packageId])[$packageId]
            ?? throw new InvalidArgumentException("No token package {$packageId} in this tenant.");
    }

    public function packages(array $packageIds): array
    {
        $ids = array_values(array_filter($packageIds, fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        $rows = $this->table('token_packages')
            ->join('products', 'products.id', '=', 'token_packages.product_id')
            ->whereIn('token_packages.id', $ids)
            ->get([
                'token_packages.id', 'products.key as product_key', 'token_packages.key', 'token_packages.name',
                'token_packages.token_count', 'token_packages.expires_after_days', 'token_packages.tax_rate_kind',
                'token_packages.active', 'token_packages.published_at',
            ]);

        // One price per package, in the package's own currency (M6.14).
        $prices = $this->table('token_package_prices')
            ->whereIn('token_package_id', $ids)
            ->get(['token_package_id', 'currency', 'amount_minor'])
            ->keyBy('token_package_id');

        $packages = [];

        foreach ($rows as $row) {
            $id = (string) $row->id;
            $price = $prices[$id] ?? throw TokenPackageRejected::noPrice($id);

            $packages[$id] = new TokenPackageRef(
                id: $id,
                productKey: (string) $row->product_key,
                key: (string) $row->key,
                name: (string) $row->name,
                tokenCount: (int) $row->token_count,
                expiresAfterDays: $row->expires_after_days === null ? null : (int) $row->expires_after_days,
                taxRateKind: (string) $row->tax_rate_kind,
                price: Money::of((int) $price->amount_minor, $this->currencies->get((string) $price->currency)),
                active: (bool) $row->active,
                publishedAt: $row->published_at === null ? null : Date::parse((string) $row->published_at)->toIso8601String(),
            );
        }

        return $packages;
    }

    public function browse(?string $cursor, int $limit): TokenPackagePage
    {
        $page = CursorPage::from(
            $this->table('token_packages')->select(['id', 'key']),
            cursor: $cursor,
            limit: $limit,
            column: 'key',
            tiebreak: 'id',
        );

        $ids = $page->items->map(fn (object $row): string => (string) $row->id)->all();
        $packages = $this->packages($ids);

        return new TokenPackagePage(
            array_values(array_map(fn (string $id): TokenPackageRef => $packages[$id], $ids)),
            $page->nextCursor,
        );
    }

    public function priceFor(string $packageId, string $currency): Money
    {
        if (! Str::isUuid($packageId)) {
            // A malformed id from a request is "no such price", not a 500.
            throw TokenPackageRejected::noPrice($packageId, $currency);
        }

        $amount = $this->table('token_package_prices')
            ->where('token_package_id', $packageId)
            ->where('currency', $currency)
            ->value('amount_minor');

        if ($amount === null) {
            throw TokenPackageRejected::noPrice($packageId, $currency);
        }

        return Money::of((int) $amount, $this->currencies->get($currency));
    }

    /**
     * @return object{active: bool, published_at: string|null, product_id: string}
     */
    private function lockedRow(string $packageId): object
    {
        $row = Str::isUuid($packageId)
            ? $this->table('token_packages')->where('id', $packageId)->lockForUpdate()->first(['active', 'published_at', 'product_id'])
            : null;

        if ($row === null) {
            throw new InvalidArgumentException("No token package {$packageId} in this tenant.");
        }

        /** @var object{active: bool, published_at: string|null, product_id: string} $row */
        return $row;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

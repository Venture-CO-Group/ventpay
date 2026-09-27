<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * What a consumer app can sell: published, active token packages (M6.4b).
 *
 * No tax rate kind and no draft state — the customer sees a package, a count
 * and a price; how it is taxed is decided when it is bought.
 */
final class SellableTokenPackageController
{
    /** A tenant's packages are few; a page bounds a mistake, not a use. */
    private const LIMIT = 200;

    public function __construct(
        private readonly TokenPackages $packages,
        private readonly DatabaseManager $database,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_key' => ['sometimes', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
        ]);

        $query = $this->database->connection()->table('token_packages')
            ->join('products', 'products.id', '=', 'token_packages.product_id')
            ->whereNotNull('token_packages.published_at')
            ->where('token_packages.active', true)
            ->orderBy('products.key')
            ->orderBy('token_packages.token_count')
            ->orderBy('token_packages.id')
            ->limit(self::LIMIT);

        if (isset($validated['product_key'])) {
            $query->where('products.key', $validated['product_key']);
        }

        $ids = $query->pluck('token_packages.id')->map(fn (mixed $id): string => (string) $id)->all();
        $packages = $this->packages->packages($ids);

        return response()->json([
            'data' => array_map(fn (string $id): array => self::sellable($packages[$id]), $ids),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function sellable(TokenPackageRef $package): array
    {
        return [
            'id' => $package->id,
            'product_key' => $package->productKey,
            'key' => $package->key,
            'name' => $package->name,
            'token_count' => $package->tokenCount,
            'expires_after_days' => $package->expiresAfterDays,
            'price' => [
                'amount_minor' => $package->price->amountMinor,
                'currency' => $package->price->currency->code,
            ],
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Support\Http\CursorPage;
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
    public function __construct(
        private readonly TokenPackages $packages,
        private readonly DatabaseManager $database,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_key' => ['sometimes', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.CursorPage::MAX_LIMIT],
            'cursor' => ['sometimes', 'string'],
        ]);

        $query = $this->database->connection()->table('token_packages')
            ->select(['id', 'key'])
            ->whereNotNull('published_at')
            ->where('active', true);

        if (isset($validated['product_key'])) {
            $query->whereIn('product_id', fn ($products) => $products->select('id')->from('products')->where('key', $validated['product_key']));
        }

        // Cursor-paged like every list: a hard cap would drop the rest
        // without a word.
        $page = CursorPage::from(
            $query,
            cursor: $validated['cursor'] ?? null,
            limit: (int) ($validated['limit'] ?? 50),
            column: 'key',
            tiebreak: 'id',
        );

        $ids = $page->items->map(fn (object $row): string => (string) $row->id)->all();
        $packages = $this->packages->packages($ids);

        return response()->json([
            'data' => array_map(fn (string $id): array => self::sellable($packages[$id]), $ids),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $page->limit],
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
            // `display` rides beside the raw shape, additively (HUMAN-QUEUE
            // #98) — the request's own language, never a value a client
            // parses back.
            'price' => $package->price->toArrayLocalized(MoneyDisplay::requestLocale()),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers;

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\TokenPackageRef;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Support\Http\CursorPage;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Token packages: the admin surface (M6.4b PR 2).
 *
 * `/v1/catalog/token-packages` is the catalogue's own — drafts included, with
 * the tax rate kind. What a consumer app offers its customers is
 * `/v1/token-packages` (SellableTokenPackageController).
 */
final class TokenPackageController
{
    public function __construct(
        private readonly TokenPackages $packages,
        private readonly Currencies $currencies,
        private readonly DatabaseManager $database,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.CursorPage::MAX_LIMIT],
            'cursor' => ['sometimes', 'string'],
        ]);

        $page = CursorPage::from(
            $this->database->connection()->table('token_packages')->select(['id', 'key']),
            cursor: $validated['cursor'] ?? null,
            limit: (int) ($validated['limit'] ?? 50),
            column: 'key',
            tiebreak: 'id',
        );

        $packages = $this->packages->packages($page->items->map(fn (object $row): string => (string) $row->id)->all());

        return response()->json([
            'data' => $page->items
                ->map(fn (object $row): array => self::admin($packages[(string) $row->id]))
                ->all(),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $page->limit],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'package_key' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9_-]+$/'],
            'name' => ['required', 'string', 'max:200'],
            'token_count' => ['required', 'integer', 'min:1'],
            'expires_after_days' => ['nullable', 'integer', 'min:1', 'max:36500'],
            'tax_rate_kind' => ['required', 'string', Rule::in(TokenPackages::RATE_KINDS)],
            'price' => ['required', 'array'],
            // `integer` alone lets "500.0" through as a string; a float never
            // becomes money here (first prohibition).
            'price.amount_minor' => ['required', 'integer', 'min:1', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! is_int($value)) {
                    $fail('The amount is an integer of minor units.');
                }
            }],
            'price.currency' => ['required', 'string', Rule::in(TokenPackages::CURRENCIES)],
        ]);

        $package = $this->packages->create(
            productKey: $validated['product_key'],
            key: $validated['package_key'],
            name: $validated['name'],
            tokenCount: (int) $validated['token_count'],
            expiresAfterDays: isset($validated['expires_after_days']) ? (int) $validated['expires_after_days'] : null,
            taxRateKind: $validated['tax_rate_kind'],
            price: Money::of($validated['price']['amount_minor'], $this->currencies->get($validated['price']['currency'])),
        );

        return response()->json(['data' => self::admin($package)], 201);
    }

    public function publish(string $package): JsonResponse
    {
        $this->assertVisible($package);

        return response()->json(['data' => self::admin($this->packages->publish($package))]);
    }

    public function deactivate(string $package): JsonResponse
    {
        $this->assertVisible($package);

        return response()->json(['data' => self::admin($this->packages->deactivate($package))]);
    }

    public function discard(string $package): Response
    {
        $this->assertVisible($package);
        $this->packages->discard($package);

        return response()->noContent();
    }

    /**
     * @return array<string, mixed>
     */
    public static function admin(TokenPackageRef $package): array
    {
        return SellableTokenPackageController::sellable($package) + [
            'tax_rate_kind' => $package->taxRateKind,
            'published' => $package->isPublished(),
            'published_at' => $package->publishedAt,
            'active' => $package->active,
        ];
    }

    private function assertVisible(string $id): void
    {
        // Another tenant's package is not found, not forbidden: 403 would
        // confirm that it exists.
        if (! Str::isUuid($id) || ! $this->database->connection()->table('token_packages')->where('id', $id)->exists()) {
            abort(404);
        }
    }
}

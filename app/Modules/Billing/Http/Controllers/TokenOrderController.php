<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Orders\TokenOrder;
use App\Modules\Billing\Domain\Orders\TokenOrderStatus;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * `/v1/token-orders` — a consumer app sells a token package (M6.4b PR 4).
 *
 * The order is charged off-session on the customer's card with a mandate; a
 * 202 means the tax is waiting for a review, and the order is finalised the
 * same day or abandoned (see `TokenPackageOrders`).
 */
final class TokenOrderController
{
    public function __construct(
        private readonly TokenPackageOrders $orders,
        private readonly Customers $customers,
        private readonly TokenPackages $packages,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'package_id' => ['required', 'string', 'uuid'],
        ]);

        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null) {
            return Problem::response(
                status: 404,
                type: 'customer-not-found',
                title: 'No customer carries that reference.',
                detail: 'The customer_ref is unknown in this tenant.',
            );
        }

        try {
            // Existence only; `open()` reads it again and decides. Another
            // tenant's package is not found, not forbidden.
            $this->packages->package($validated['package_id']);
        } catch (InvalidArgumentException) {
            return Problem::response(
                status: 404,
                type: 'token-package-not-found',
                title: 'No such token package.',
                detail: 'The package_id is unknown in this tenant.',
            );
        }

        // The idempotency middleware requires the key on every POST; the
        // order's id is derived from it, so a retry lands on the same order.
        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if (! $identity instanceof ServiceIdentity) {
            // An order is placed by a consumer app, named by its token; the
            // order's id is derived from that name.
            abort(403);
        }

        $order = $this->orders->place(
            $customer->id,
            $validated['package_id'],
            $identity->clientId,
            (string) $request->header('Idempotency-Key'),
        );

        return response()->json(['data' => self::shape($order)], $order->status === TokenOrderStatus::TaxReview ? 202 : 201);
    }

    public function show(string $order): JsonResponse
    {
        $found = $this->orders->find($order);

        // The id-based mirror of the `customer_ref` guard every other path
        // here enforces through `findByExternalRef()` (SHOULD #5, wizard
        // packet 1 review): this lookup is by ORDER id, which carries no
        // prefix of its own to check, so the order's OWN customer is checked
        // instead — a prefixed client naming another app's order is told the
        // same "not found" an unknown order id gets.
        if ($found === null || ! $this->customers->visibleToCaller($found->sale->document->customerId)) {
            abort(404);
        }

        return response()->json(['data' => self::shape($found)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function shape(TokenOrder $order): array
    {
        $document = $order->sale->document;

        return [
            'id' => $document->id,
            'status' => $order->status->value,
            'customer_id' => $document->customerId,
            'package_id' => $order->sale->packageId,
            'product_key' => $order->sale->productKey,
            'token_count' => $order->sale->tokenCount,
            'expires_after_days' => $order->sale->expiresAfterDays,
            // `display` rides beside the raw shape, additively (HUMAN-QUEUE
            // #98) — the request's own language, never a value a client
            // parses back.
            'subtotal' => $document->subtotal->toArrayLocalized(MoneyDisplay::requestLocale()),
            'tax' => $document->tax->toArrayLocalized(MoneyDisplay::requestLocale()),
            'total' => $document->total->toArrayLocalized(MoneyDisplay::requestLocale()),
            'billing_document_id' => $document->id,
        ];
    }
}

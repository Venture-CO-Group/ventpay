<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * `/v1/merchants/{merchant}/customers/{customer}/payment-methods` (Connect
 * V4b, ADR 0012 12.3): the guest's cards an off-session charge may use, and
 * the way to take one back. A merchant, guest or card this caller may not see
 * is a 404 — the same answer as one that does not exist.
 */
final class MerchantPaymentMethodController
{
    public function __construct(
        private readonly MerchantPaymentMethods $methods,
        private readonly Merchants $merchants,
        private readonly Customers $customers,
    ) {}

    public function index(Request $request, string $merchant, string $customer): JsonResponse
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'string', 'max:256'],
        ]);
        $limit = (int) ($validated['limit'] ?? 50);

        if (! $this->visible($merchant, $customer)) {
            return self::notFound();
        }

        try {
            $page = $this->methods->forCustomer($merchant, $customer, $validated['cursor'] ?? null, $limit);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not usable.']);
        }

        return response()->json(['data' => array_map(fn (MerchantPaymentMethodView $m): array => [
            'id' => $m->id,
            'type' => 'card',
            'brand' => $m->brand->value,
            'last4' => $m->last4,
            'exp_month' => $m->expMonth,
            'exp_year' => $m->expYear,
            'scope' => $m->scope,
            'mandate_recorded_at' => Carbon::instance($m->mandateRecordedAt)->toIso8601ZuluString(),
        ], $page->methods), 'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $limit]]);
    }

    public function destroy(string $merchant, string $customer, string $paymentMethod): JsonResponse|Response
    {
        if (! $this->visible($merchant, $customer) || ! $this->methods->detach($merchant, $customer, $paymentMethod)) {
            return self::notFound();
        }

        return response()->noContent();
    }

    private function visible(string $merchant, string $customer): bool
    {
        return Str::isUuid($merchant) && Str::isUuid($customer)
            && $this->merchants->find($merchant) !== null
            && $this->customers->visibleToCaller($customer);
    }

    private static function notFound(): JsonResponse
    {
        return Problem::response(404, 'not-found', 'Not found.', 'No such merchant, customer or saved card is visible to this caller.');
    }
}

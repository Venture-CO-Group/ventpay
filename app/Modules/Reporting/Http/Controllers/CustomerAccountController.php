<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerRef;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Reporting\Domain\Contracts\CustomerAccountReport;
use App\Modules\Reporting\Domain\CustomerAccount\CustomerLicence;
use App\Modules\Reporting\Domain\CustomerAccount\SpendNotConvertible;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * `/v1/customers/{customer}/licences` and `…/spend` — one customer's account
 * for the customer's own hub (ventHub, `customers.read`).
 *
 * WHO. `{customer}` is the caller's own reference: a bare id (ventHub sends
 * the ventSSO organisation id) gets the caller's prefix, a full one is taken
 * as it is, and `findByExternalRef()` hides another app's customer. Another
 * tenant's customer is behind row level security. All of them — and a
 * malformed id — are the same 404.
 *
 * WHAT. Forint, already converted at the MNB rate: ventHub never converts and
 * refuses an answer that is not `HUF` / `mnb`. No card, provider or personal
 * data: an app key, a state, seat counts and amounts.
 */
final class CustomerAccountController
{
    private const REFERENCE = '/^(?:[a-z][a-z0-9-]*:)?[A-Za-z0-9._-]{1,128}\z/';

    public function __construct(
        private readonly Customers $customers,
        private readonly CustomerAccountReport $report,
        private readonly TenantContext $tenants,
    ) {}

    public function licences(string $customer): JsonResponse
    {
        $found = $this->customer($customer);

        if ($found === null) {
            return self::notFound();
        }

        return self::private(response()->json([
            'data' => array_map(fn (CustomerLicence $licence): array => [
                'app' => $licence->app,
                'state' => $licence->state,
                // ventPay knows the seats paid for, not the ones in use.
                'seats_used' => null,
                'seats_total' => $licence->seatsTotal,
                'monthly_huf' => $licence->monthlyHuf,
                'kind' => $licence->kind,
                'currency' => $licence->currency,
                // Additive (2026-12-27): false is a test-card subscription. A
                // reader that hands out access must not act on it (ventSSO).
                'livemode' => $this->tenants->mode()->isLive(),
            ], $this->report->licences($found->id, Carbon::now())),
        ]));
    }

    public function spend(Request $request, string $customer): JsonResponse
    {
        $validated = $request->validate([
            'months' => ['sometimes', 'integer', 'min:1', 'max:24'],
        ]);

        $found = $this->customer($customer);

        if ($found === null) {
            return self::notFound();
        }

        try {
            $spend = $this->report->spend($found->id, Carbon::now(), (int) ($validated['months'] ?? 6));
        } catch (SpendNotConvertible) {
            return Problem::response(
                status: 503,
                type: 'fx-unavailable',
                title: 'The spend cannot be stated in HUF right now.',
                detail: 'A billed amount has no usable MNB exchange rate for its day.',
            );
        }

        $data = [];

        foreach ($spend->months as $month => $amount) {
            $data[] = ['month' => $month, 'amount_huf' => $amount];
        }

        return self::private(response()->json([
            'currency' => 'HUF',
            'fx_source' => $spend->fxSource,
            'data' => $data,
        ]));
    }

    private function customer(string $reference): ?CustomerRef
    {
        // Checked before any lookup: free text never reaches a query, and
        // a malformed id reads exactly like an unknown one.
        if (preg_match(self::REFERENCE, $reference) !== 1) {
            return null;
        }

        return $this->customers->findByExternalRef($this->customers->qualifyExternalRef($reference));
    }

    private static function notFound(): JsonResponse
    {
        return Problem::response(
            status: 404,
            type: 'customer-not-found',
            title: 'No customer carries that reference.',
            detail: 'The customer is unknown to this caller.',
        );
    }

    /** One organisation's money: never kept by a shared cache. */
    private static function private(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}

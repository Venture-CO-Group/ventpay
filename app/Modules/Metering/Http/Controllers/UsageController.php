<?php

declare(strict_types=1);

namespace App\Modules\Metering\Http\Controllers;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Platform\Http\Problem\Problem;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;

/**
 * `POST /v1/usage` — one of the four things a consumer app sees
 * (specifikáció 3.4).
 *
 * TWO keys, two layers, the same arrangement the token endpoints use. The
 * platform's `Idempotency-Key` makes the same REQUEST return the same
 * response; the `reference` makes the same BATCH cost money once, however many
 * requests it arrives in. A caller may generate a fresh header for every
 * attempt and still be charged once.
 */
final class UsageController extends Controller
{
    public function __construct(
        private readonly UsageRecords $usage,
        private readonly Customers $customers,
        private readonly Subscriptions $subscriptions,
    ) {}

    public function record(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer_ref' => ['required', 'string', 'max:255'],
            'meter' => ['required', 'string', 'max:64'],
            // Integer. A usage quantity counts things that happened, and a
            // fractional one would be a measurement — which this is not, and
            // which would put a float next to money.
            'quantity' => ['required', 'integer', 'min:1'],
            // When it HAPPENED. Not when it was sent: a batch reported after
            // an outage belongs to the moment it describes, and the two are
            // separate columns for exactly that reason.
            'occurred_at' => ['required', 'date'],
            'reference' => ['required', 'string', 'max:190'],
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

        $subscriptions = $this->subscriptions->forCustomer($customer->id);

        if ($subscriptions === []) {
            // Usage has to attach to a subscription, because that is what the
            // price — and therefore the meter's unit cost — hangs on. Reported
            // against nothing, it would sit in the table and never reach an
            // invoice, and the reporter would find out at the end of the
            // quarter.
            return Problem::response(
                status: 404,
                type: 'no-subscription',
                title: 'That customer has no subscription to record usage against.',
                detail: 'Usage is priced by a subscription; there is none for this customer.',
            );
        }

        $record = $this->usage->record(
            subscriptionId: $subscriptions[0]->id,
            meterKey: $validated['meter'],
            quantity: (int) $validated['quantity'],
            occurredAt: Carbon::parse($validated['occurred_at']),
            reference: $validated['reference'],
        );

        return response()->json([
            'usage_id' => $record->id,
            'meter' => $record->meterKey,
            'quantity' => $record->quantity,
            // Whether this has already reached an invoice. A reporter checking
            // its own books needs to tell "recorded" from "charged".
            'billed' => $record->billedOnDocumentId !== null,
        ], 201);
    }
}

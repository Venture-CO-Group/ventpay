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
            // A ceiling as well as a floor. Without one a reporter sending
            // nanoseconds where it meant milliseconds writes a quantity that
            // no unit price can multiply, and the billing run then fails for
            // that subscription every hour — the table is append-only, so
            // there is no way back that does not involve a person and a psql
            // prompt.
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000000000'],
            // When it HAPPENED. Not when it was sent: a batch reported after
            // an outage belongs to the moment it describes, and the two are
            // separate columns for exactly that reason.
            'occurred_at' => ['required', 'date'],
            // The reserved prefix is what the retention sweep selects on: a
            // reporter naming its batch that way would opt itself out of
            // redaction and keep somebody's string in our tables for ever.
            // Refused in the validator so the caller gets a field error rather
            // than a generic bad request; the domain refuses it too, for
            // anything arriving another way.
            'reference' => ['required', 'string', 'max:190', 'not_regex:/^\[retention\]/'],
            // Optional while the customer has exactly one billable
            // subscription, required the moment they have two — see below.
            'subscription_id' => ['sometimes', 'uuid'],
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

        // Only the ones that can accrue. `forCustomer()` returns every
        // subscription the customer ever had, oldest first and unfiltered by
        // state — so taking the first meant usage landed on the CANCELLED one,
        // was accepted with a 201, and was never billed. Ten thousand forints
        // of it, and the reporter believing we were charging.
        //
        // `accruesUsage()`, not `hasDocumentForPeriod()`: the second says of
        // itself that it is a provisional answer to a proration question, and
        // using it here would make this endpoint change behaviour the day
        // somebody swaps it. It also excluded TRIALS, so a trialing customer's
        // reports were refused and their consumption simply lost.
        $billable = array_values(array_filter(
            $this->subscriptions->forCustomer($customer->id),
            fn ($subscription): bool => $subscription->state->accruesUsage(),
        ));

        if ($billable === []) {
            // Usage has to attach to a subscription, because that is what the
            // price — and therefore the meter's unit cost — hangs on. Reported
            // against nothing, it would sit in the table and never reach an
            // invoice, and the reporter would find out at the end of the
            // quarter.
            return Problem::response(
                status: 404,
                type: 'no-subscription',
                title: 'That customer has no billable subscription to record usage against.',
                detail: 'Usage is priced by a subscription; this customer has none that is being billed.',
            );
        }

        $subscriptionId = $validated['subscription_id'] ?? null;

        if ($subscriptionId === null && count($billable) > 1) {
            // Two products, two subscriptions, two different unit prices.
            // Choosing for the caller would put the usage on one of them at
            // random, and nothing afterwards could tell that it was the wrong
            // one — the invoice would simply be for the wrong amount.
            return Problem::response(
                status: 409,
                type: 'ambiguous-subscription',
                title: 'That customer has more than one billable subscription.',
                detail: 'Name the subscription with subscription_id; usage is priced by the subscription it belongs to.',
            );
        }

        $subscriptionId ??= $billable[0]->id;

        if (! in_array($subscriptionId, array_map(fn ($s): string => $s->id, $billable), true)) {
            return Problem::response(
                status: 404,
                type: 'no-subscription',
                title: 'That subscription is not one of this customer\'s billable subscriptions.',
                detail: 'Usage is priced by a subscription; name one that belongs to this customer and is being billed.',
            );
        }

        $record = $this->usage->record(
            subscriptionId: $subscriptionId,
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

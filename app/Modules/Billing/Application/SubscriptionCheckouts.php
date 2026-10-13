<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Billing\Domain\Checkout\SubscriptionAlreadyHeld;
use App\Modules\Billing\Domain\Checkout\SubscriptionCheckout;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionRef;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A subscription that starts on the provider's hosted card page
 * (HUMAN-QUEUE #119).
 *
 * The page saves a card and charges nothing. The subscription is created
 * `incomplete` and becomes `active` when the provider confirms the card and
 * the consent — the "first payment" of specifikáció 9.1 is, in setup mode,
 * the authority to charge; the first charge itself is the billing cycle's,
 * at the end of the period, like every later one. Without a confirmed card
 * the subscription expires as `incomplete_expired` and entitles nobody.
 */
final readonly class SubscriptionCheckouts
{
    private const CLIENT_REFERENCE_PREFIX = 'subscription:';

    public function __construct(
        private Customers $customers,
        private Subscriptions $subscriptions,
        private Checkouts $checkouts,
        private DatabaseManager $database,
    ) {}

    public function start(
        string $customerId,
        string $planVersionId,
        string $currency,
        string $interval,
        int $intervalCount,
        string $successUrl,
        string $cancelUrl,
        string $idempotencyKey,
        ?BillingProfile $billing = null,
        ?string $invoiceEmail = null,
    ): SubscriptionCheckout {
        // Under the customer's lock: two checkouts started at once — a double
        // click, two tabs — must not both see "nothing running" and leave two
        // subscriptions waiting for a card.
        $subscription = $this->database->connection()->transaction(function () use (
            $customerId, $planVersionId, $currency, $interval, $intervalCount, $idempotencyKey, $billing, $invoiceEmail
        ): SubscriptionRef {
            $this->customers->lock($customerId);

            $earlier = $this->checkouts->findByIdempotencyKey($idempotencyKey);

            if ($earlier !== null) {
                // The same request again — after a timeout, say. Its
                // subscription, not a second one; the checkout below finishes
                // the provider call if that is what never came back.
                return $this->subscriptions->find($this->subscriptionOf($earlier->clientReference) ?? '');
            }

            foreach ($this->subscriptions->forCustomer($customerId) as $held) {
                if ($held->state === SubscriptionState::Incomplete) {
                    // An earlier page nobody finished. It is left behind, not
                    // kept alongside: finished late, it activates nothing.
                    $this->subscriptions->transition($held->id, SubscriptionState::IncompleteExpired, 'superseded by a new checkout');
                } elseif (! in_array($held->state, [SubscriptionState::IncompleteExpired, SubscriptionState::Canceled], true)) {
                    throw SubscriptionAlreadyHeld::by($customerId, $held->id);
                }
            }

            $this->prefillBilling($customerId, $currency, $billing, $invoiceEmail);

            return $this->subscriptions->create($customerId, $planVersionId, $currency, $interval, $intervalCount);
        });

        // Outside the lock: a provider round trip does not hold a customer row.
        $checkout = $this->checkouts->start(
            $customerId,
            $successUrl,
            $cancelUrl,
            self::CLIENT_REFERENCE_PREFIX.$subscription->id,
            $idempotencyKey,
        );

        return new SubscriptionCheckout(
            $checkout,
            $subscription,
            $this->customers->billingCountry($customerId) === null ? ['billing_address'] : [],
        );
    }

    /**
     * The outbox's `checkout.completed`, for a checkout this class started.
     * Idempotent: an active subscription stays as it is.
     */
    public function complete(string $checkoutId, string $clientReference): void
    {
        $subscriptionId = $this->subscriptionOf($clientReference);

        if ($subscriptionId === null) {
            return;
        }

        $this->database->connection()->transaction(function () use ($checkoutId, $subscriptionId): void {
            $subscription = $this->subscriptions->find($subscriptionId);

            // The same lock `start()` takes, and the same question asked
            // again: a page finished while another subscription of the
            // customer's is already running activates nothing — two running
            // subscriptions are two charges every period.
            $this->customers->lock($subscription->customerId);
            $subscription = $this->subscriptions->find($subscriptionId);

            if ($subscription->state === SubscriptionState::IncompleteExpired) {
                // Expired or superseded before the page was finished. The card
                // is saved; the subscription is not brought back.
                Log::warning('A checkout completed for a subscription that is no longer waiting for it.', [
                    'checkout_id' => $checkoutId,
                    'subscription_id' => $subscriptionId,
                ]);

                return;
            }

            if ($subscription->state !== SubscriptionState::Incomplete) {
                return;
            }

            foreach ($this->subscriptions->forCustomer($subscription->customerId) as $held) {
                if ($held->id !== $subscriptionId && ! in_array($held->state, [SubscriptionState::Incomplete, SubscriptionState::IncompleteExpired, SubscriptionState::Canceled], true)) {
                    Log::error('A checkout completed while the customer already holds a running subscription; not activated.', [
                        'checkout_id' => $checkoutId,
                        'subscription_id' => $subscriptionId,
                        'running_subscription_id' => $held->id,
                    ]);

                    return;
                }
            }

            $this->subscriptions->transition($subscriptionId, SubscriptionState::Active, 'checkout:'.$checkoutId);
        });
    }

    private function subscriptionOf(string $clientReference): ?string
    {
        if (! str_starts_with($clientReference, self::CLIENT_REFERENCE_PREFIX)) {
            return null;
        }

        $id = substr($clientReference, strlen(self::CLIENT_REFERENCE_PREFIX));

        return Str::isUuid($id) ? $id : null;
    }

    /**
     * The billing details the person consented to share through ventSSO
     * (`venture:billing`), written only where the customer has none yet — a
     * checkout is not where an existing address gets overwritten.
     */
    private function prefillBilling(string $customerId, string $currency, ?BillingProfile $billing, ?string $invoiceEmail): void
    {
        if ($this->customers->billingCountry($customerId) !== null) {
            return;
        }

        $address = $billing?->address;
        $country = isset($address['country']) ? strtoupper($address['country']) : null;

        if ($country === null || preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return;
        }

        $addressId = $this->customers->setBillingAddress(
            $customerId,
            $country,
            $address['postal_code'] ?? null,
            $address['locality'] ?? null,
            $address['street_address'] ?? null,
        );

        $this->customers->setBillingProfile($customerId, $currency, $addressId, null, $invoiceEmail);
    }
}

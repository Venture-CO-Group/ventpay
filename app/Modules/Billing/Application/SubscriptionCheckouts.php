<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Billing\Domain\Checkout\SubscriptionAlreadyHeld;
use App\Modules\Billing\Domain\Checkout\SubscriptionCheckout;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\TaxIdentityRef;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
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
 * the authority to charge; the first charge itself is the billing cycle's —
 * right after activation when billing in advance, at the end of the period
 * in arrears. Without a confirmed card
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
        private TenantContext $tenants,
        private Catalogue $catalogue,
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
        int $quantity = 1,
    ): SubscriptionCheckout {
        // Under the customer's lock: two checkouts started at once — a double
        // click, two tabs — must not both see "nothing running" and leave two
        // subscriptions waiting for a card.
        $subscription = $this->database->connection()->transaction(function () use (
            $customerId, $planVersionId, $currency, $interval, $intervalCount, $idempotencyKey, $billing, $invoiceEmail, $quantity
        ): SubscriptionRef {
            $this->customers->lock($customerId);

            $earlier = $this->checkouts->findByIdempotencyKey($idempotencyKey);

            if ($earlier !== null) {
                // The same request again — after a timeout, say. Its
                // subscription, not a second one; the checkout below finishes
                // the provider call if that is what never came back.
                return $this->subscriptions->find($this->subscriptionOf($earlier->clientReference) ?? '');
            }

            foreach ($this->ofSameProduct($customerId, $planVersionId) as $held) {
                if ($held->state === SubscriptionState::Incomplete) {
                    // An earlier page nobody finished. It is left behind, not
                    // kept alongside: finished late, it activates nothing.
                    $this->subscriptions->transition($held->id, SubscriptionState::IncompleteExpired, 'superseded by a new checkout');
                } elseif (! in_array($held->state, [SubscriptionState::IncompleteExpired, SubscriptionState::Canceled], true)) {
                    throw SubscriptionAlreadyHeld::by($customerId, $held->id);
                }
            }

            $this->prefillBilling($customerId, $currency, $billing, $invoiceEmail);

            return $this->subscriptions->create($customerId, $planVersionId, $currency, $interval, $intervalCount, quantity: $quantity);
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
            $this->missingBilling($customerId, $billing),
            // What the subscription holds — on a replayed key, the first call's.
            $this->subscriptions->quantityOf($subscription->id),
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

        $activated = (bool) $this->database->connection()->transaction(function () use ($checkoutId, $subscriptionId): bool {
            $subscription = $this->subscriptions->find($subscriptionId);

            // The same lock `start()` takes, and the same question asked
            // again: a page finished while another subscription of the
            // customer's to the same product is already running activates
            // nothing — two running ones are two charges every period.
            $this->customers->lock($subscription->customerId);
            $subscription = $this->subscriptions->find($subscriptionId);

            if ($subscription->state === SubscriptionState::IncompleteExpired) {
                // Expired or superseded before the page was finished. The card
                // is saved; the subscription is not brought back.
                Log::warning('A checkout completed for a subscription that is no longer waiting for it.', [
                    'checkout_id' => $checkoutId,
                    'subscription_id' => $subscriptionId,
                ]);

                return false;
            }

            if ($subscription->state !== SubscriptionState::Incomplete) {
                return false;
            }

            foreach ($this->ofSameProduct($subscription->customerId, $subscription->planVersionId) as $held) {
                if ($held->id !== $subscriptionId && ! in_array($held->state, [SubscriptionState::Incomplete, SubscriptionState::IncompleteExpired, SubscriptionState::Canceled], true)) {
                    Log::error('A checkout completed while the customer already holds a running subscription; not activated.', [
                        'checkout_id' => $checkoutId,
                        'subscription_id' => $subscriptionId,
                        'running_subscription_id' => $held->id,
                    ]);

                    return false;
                }
            }

            $this->subscriptions->transition($subscriptionId, SubscriptionState::Active, 'checkout:'.$checkoutId);

            return true;
        });

        if ($activated && config('ventpay.billing.timing') === 'advance') {
            // Paid up front (HUMAN-QUEUE #119 (a)): the first period is billed
            // and charged now, not at the next hourly pass. Queued, after the
            // activation has committed — the pass must see the subscription
            // active — one waiting per tenant (BillTenantNow).
            BillTenantNow::dispatch($this->tenants->id(), $this->tenants->mode())->afterCommit();
        }
    }

    /**
     * The customer's subscriptions to the product this plan version belongs to.
     *
     * One running subscription PER PRODUCT (ventHub, 2026-12-27): an
     * organisation buys ventMail and ventTask side by side, each its own
     * subscription; a second one to the same app is still a double charge. A
     * customer of a one-product tenant sees no difference. A version whose
     * product cannot be told counts as the same product: refusing a sale is
     * the smaller mistake.
     *
     * @return list<SubscriptionRef>
     */
    private function ofSameProduct(string $customerId, string $planVersionId): array
    {
        $held = $this->subscriptions->forCustomer($customerId);
        $products = $this->catalogue->productKeysOf([$planVersionId, ...array_map(fn (SubscriptionRef $s): string => $s->planVersionId, $held)]);
        $wanted = $products[$planVersionId] ?? null;

        return array_values(array_filter($held, fn (SubscriptionRef $s): bool => $wanted === null || ($products[$s->planVersionId] ?? $wanted) === $wanted));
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
        $known = $this->customers->billingCountry($customerId);

        if ($known !== null) {
            $this->completeCompanyIdentity($customerId, $known, $billing);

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

        $this->customers->setBillingProfile(
            $customerId,
            $currency,
            $addressId,
            $this->recordTaxIdentities($customerId, $country, $billing),
            $invoiceEmail,
        );
    }

    /**
     * A business buyer's tax numbers (HUMAN-QUEUE #119 (b)), and which one the
     * invoice is made out under.
     *
     * Both are kept when both are given. The profile points at the national
     * number for a Hungarian buyer — a domestic invoice carries the adószám —
     * and at the community VAT number for anyone else, which is the one a
     * cross-border reverse charge rests on. "HU" is the invoicer's
     * jurisdiction (Számlázz.hu), not a tax rule. Recorded unvalidated, like
     * every tax identity (specifikáció 11.3).
     */
    private function recordTaxIdentities(string $customerId, string $country, ?BillingProfile $billing): ?string
    {
        $community = null;
        $national = null;

        if ($billing?->euVatNumber !== null) {
            $vat = strtoupper(str_replace(' ', '', $billing->euVatNumber));
            $prefix = substr($vat, 0, 2);
            // Greece's VAT numbers say EL, its country code GR.
            $community = $this->customers->setTaxIdentity($customerId, 'eu_vat', $vat, $prefix === 'EL' ? 'GR' : $prefix);
        }

        if ($billing?->taxNumber !== null) {
            $national = $this->customers->setTaxIdentity($customerId, 'tax_number', $billing->taxNumber, $country);
        }

        return $country === 'HU' ? ($national ?? $community) : ($community ?? $national);
    }

    /**
     * A known customer's profile gains the company's tax number — only when
     * it has none yet, and only when the customer already IS that company.
     * The invoice is made out to the customer's name; a private person's
     * name above a company's tax number would be an invoice to nobody, and
     * renaming a customer is not something a checkout decides.
     */
    private function completeCompanyIdentity(string $customerId, string $country, ?BillingProfile $billing): void
    {
        if ($billing?->companyName === null
            || $this->customers->billingTaxIdentity($customerId) !== null
            || $this->customers->find($customerId)->name !== $billing->companyName) {
            return;
        }

        $identityId = $this->recordTaxIdentities($customerId, $country, $billing);

        if ($identityId !== null) {
            $this->customers->attachTaxIdentity($customerId, $identityId);
        }
    }

    private function invoiceable(?TaxIdentityRef $identity): bool
    {
        if ($identity === null) {
            return false;
        }

        $hungarian = strtoupper($identity->country) === 'HU';

        return ($identity->kind === 'tax_number' && $hungarian) || ($identity->kind === 'eu_vat' && ! $hungarian);
    }

    /**
     * What the invoice still lacks: the address for anyone, and — for a buyer
     * who named a company — a tax number the invoice can carry. The same
     * reading the invoice makes: a Hungarian company needs its adószám, a
     * company elsewhere its community VAT number.
     *
     * @return list<string>
     */
    private function missingBilling(string $customerId, ?BillingProfile $billing): array
    {
        $missing = [];

        if ($this->customers->billingCountry($customerId) === null) {
            $missing[] = 'billing_address';
        }

        if ($billing?->companyName !== null && ! $this->invoiceable($this->customers->billingTaxIdentity($customerId))) {
            $missing[] = 'tax_number';
        }

        return $missing;
    }
}

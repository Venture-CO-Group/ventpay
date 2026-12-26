<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Customers\Domain\BillingAddressRef;
use App\Modules\Customers\Domain\CustomerRef;
use App\Modules\Customers\Domain\ExternalRefPrefixMismatch;
use App\Modules\Customers\Domain\TaxIdentityRef;

/**
 * Who is being billed.
 *
 * ventPay stores the billing relationship, not the person's account: identity
 * belongs to ventSSO, and a customer here is the party an invoice is made out
 * to.
 */
interface Customers
{
    public function create(string $name, ?string $email = null, ?string $externalRef = null): CustomerRef;

    public function find(string $customerId): CustomerRef;

    /**
     * By the reference the consuming app knows them as — `ventstudio:tenant_42`.
     *
     * A prefixed service client (ADR 0003 "Előtag-védelem") gets the SAME
     * null a genuinely unknown reference gets when the match belongs to
     * another app's prefix (SHOULD #5, wizard packet 1 review) — the write
     * guard's mirror on the read side: `ventcookie`'s token asking about
     * `ventsign:tenant_1` learns nothing more than it would about a
     * reference that does not exist at all.
     *
     * @return CustomerRef|null null when nobody in this tenant carries it, or
     *                          when it belongs to another app's prefix —
     *                          deliberately the same answer, which the caller
     *                          must be able to tell apart from a customer who
     *                          has nothing
     */
    public function findByExternalRef(string $externalRef): ?CustomerRef;

    /**
     * The caller's reference in full: a bare opaque id (no `prefix:`) gets the
     * CURRENT caller's own `customer_ref_prefix` — ventHub names a customer by
     * its ventSSO organisation id, and `venthub:` is the only namespace that id
     * could belong to for that caller. Anything with a colon is returned as it
     * is, as is everything from a caller with no prefix of its own: nothing is
     * widened, the prefix guards still decide what the result may touch.
     */
    public function qualifyExternalRef(string $reference): string;

    /**
     * The caller's prefix rule for `$externalRef`, checked on its own — for a
     * caller that must refuse a foreign reference BEFORE looking it up, so
     * the answer cannot tell whether it exists (V4c review NIT).
     *
     * @throws ExternalRefPrefixMismatch
     */
    public function assertExternalRefAllowed(string $externalRef): void;

    /**
     * Whether the caller may be shown anything about this ALREADY-RESOLVED
     * customer id (SHOULD #5, wizard packet 1 review) — the id-based mirror
     * of `findByExternalRef()`'s own filter, for the one caller
     * (`TokenOrderController::show()`) that looks a customer up by an id it
     * already holds rather than by `external_ref`.
     *
     * Always true for anybody but a service client with a configured
     * `customer_ref_prefix`. For one of those, true only when the customer's
     * own `external_ref` carries exactly that prefix — a customer with no
     * reference, or one belonging to another app, is not visible.
     */
    public function visibleToCaller(string $customerId): bool;

    /**
     * The reference the consuming app gave this customer at `create()` — the
     * reverse of `findByExternalRef()`.
     *
     * A webhook only ever carries OUR `customer_id`; a family app that only
     * knows ITS OWN reference (the one it queries `/v1/entitlements` and
     * `/v1/tokens/balance` with) cannot tell which of its own tenants a
     * change is about without this. Null when none was recorded, which a
     * producer publishes as-is rather than guessing.
     */
    public function externalRefOf(string $customerId): ?string;

    /**
     * Records where the customer is, which is what decides the tax treatment
     * (spec 11.1) and what appears on the invoice.
     */
    public function setBillingAddress(
        string $customerId,
        string $country,
        ?string $postalCode = null,
        ?string $city = null,
        ?string $line1 = null,
        ?string $line2 = null,
    ): string;

    /**
     * A VAT number or equivalent. Recorded unvalidated: VIES confirmation is
     * a separate act with its own date (spec 11.3), and "never checked" must
     * not look like "checked and valid".
     */
    public function setTaxIdentity(string $customerId, string $kind, string $value, string $country): string;

    /**
     * Points an existing billing profile at this tax identity, leaving the
     * rest of the profile as it is. A no-op without a profile.
     */
    public function attachTaxIdentity(string $customerId, string $taxIdentityId): void;

    public function setBillingProfile(
        string $customerId,
        string $currency,
        ?string $billingAddressId = null,
        ?string $taxIdentityId = null,
        ?string $invoiceEmail = null,
    ): string;

    /**
     * The billing country, which the tax decision needs (spec 11.1). Null when
     * no address has been recorded yet.
     */
    public function billingCountry(string $customerId): ?string;

    /**
     * The billing address, whole, for the one caller that needs all of it.
     *
     * `billingCountry()` answers the tax question and stops there, which is
     * right for every caller but one: the provider's invoice schema makes the
     * postcode, the city and the street REQUIRED, so a fiscal document cannot
     * be built without them. Read through here rather than out of the
     * `addresses` table, because that table is this module's.
     *
     * @return BillingAddressRef|null null when the customer has no billing
     *                                address at all — which a caller must be
     *                                able to tell from one that is incomplete
     */
    public function billingAddress(string $customerId): ?BillingAddressRef;

    /**
     * The tax identity the billing profile points at — the one an invoice is
     * made out under, and the one the tax decision reads (specifikáció 11.1:
     * a business customer and its VAT number). Null when the profile names
     * none, which the decision reads as a consumer.
     */
    public function billingTaxIdentity(string $customerId): ?TaxIdentityRef;

    /**
     * The address a payment or dunning notice should reach.
     *
     * The billing profile's own `invoice_email` when one has been recorded —
     * a customer may want statements at a different address than the one
     * they signed up with — the address given at `create()` otherwise. Null
     * when neither exists, which a caller reading this to decide whether to
     * send anything at all must be able to tell apart from an empty string.
     *
     * Also null once `forget()` has run: it clears both fields, on purpose,
     * and a notice that still reached a forgotten customer would undo the
     * erasure a mail at a time.
     */
    public function billingEmail(string $customerId): ?string;

    /**
     * Empties the customer's personal data in place (M6.6; the model of
     * HUMAN-QUEUE #10): the name becomes a placeholder, the e-mail and the
     * consuming app's reference go, every address and tax identity is
     * deleted, the invoice e-mail is cleared. The row stays — documents and
     * payments point at it — and nothing new may be written onto it after.
     *
     * Only the Customers half. Whether the customer MAY be forgotten, and what
     * other modules hold, is the application service's (`ForgetCustomer`).
     * Idempotent: forgetting a forgotten customer changes nothing.
     */
    public function forget(string $customerId): void;

    public function isForgotten(string $customerId): bool;

    /**
     * Refuses a forgotten customer, holding the row SHARED until the caller's
     * transaction ends. Every module that writes something new about a
     * customer (a subscription, a card) calls this inside the transaction
     * that writes it: the share lock waits for a forget in progress, and a
     * forget waits for the write — so neither can slip in between the other's
     * check and its commit.
     */
    public function assertWritable(string $customerId): void;

    /**
     * Holds the customer row EXCLUSIVELY until the caller's transaction ends —
     * for the forget, whose checks and writes must not interleave with a new
     * subscription or card.
     */
    public function lock(string $customerId): void;
}

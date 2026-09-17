<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Customers\Domain\CustomerRef;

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
     * @return CustomerRef|null null when nobody in this tenant carries it,
     *                          which the caller must be able to tell apart
     *                          from a customer who has nothing
     */
    public function findByExternalRef(string $externalRef): ?CustomerRef;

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
}

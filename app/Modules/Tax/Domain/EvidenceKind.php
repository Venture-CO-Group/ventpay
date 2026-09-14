<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

/**
 * The sources the specification accepts for a consumer's location (11.2).
 *
 * A closed set on purpose: "some other indication" is how a weak signal ends up
 * counting as one of the two required pieces.
 */
enum EvidenceKind: string
{
    case BillingAddress = 'billing_address';

    /**
     * Derived from the checkout request's address and then thrown away. The
     * country is what the tax decision needs; the address is what a breach
     * would leak, and the fourteen prohibitions forbid storing it.
     */
    case IpCountry = 'ip_country';

    /** The issuing country of the payment instrument, as the provider reports it. */
    case PaymentMethodCountry = 'payment_method_country';

    case PhoneCountry = 'phone_country';
}

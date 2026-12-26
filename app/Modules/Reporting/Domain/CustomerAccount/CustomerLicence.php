<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain\CustomerAccount;

/**
 * One product a customer holds, as ventHub's Admin & Ops screen shows it.
 *
 * `seatsUsed` is not here on purpose: ventPay knows the seats PAID FOR (the
 * subscription's quantity), never how many of them people use — that is
 * ventSSO's membership, and a number invented here would be shown to a
 * customer as a fact.
 */
final readonly class CustomerLicence
{
    public const KIND_PAID = 'paid';

    public const KIND_INCLUDED = 'included';

    public function __construct(
        /** The product key — ventHub's catalog key (`ventdocs`). */
        public string $app,
        public string $state,
        public int $seatsTotal,
        /**
         * The listed price a month, in forint (minor units, HUF exponent 0),
         * or null when it cannot be stated with one rounding: a usage-based
         * or tiered price, a foreign-currency price on a non-monthly interval,
         * or no MNB quotation.
         */
        public ?int $monthlyHuf,
        public string $kind,
        /** The subscription's own currency, which the forint figure came from. */
        public string $currency,
    ) {}
}

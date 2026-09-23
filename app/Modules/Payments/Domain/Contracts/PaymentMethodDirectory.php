<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Payment\PaymentMethodSummary;

/**
 * A customer's payment methods, as a person may see them.
 *
 * WHAT A CUSTOMER RECOGNISES THEIR CARD BY, AND NOTHING MORE: the brand and
 * the last four digits. Not the expiry — the second prohibition names it as
 * card data, and the table does not store it. Not the provider's token —
 * useless outside its account, but it is still the one handle that charges
 * this customer, and a screen has no use for it. Not the provider's name,
 * which is what the seventh prohibition keeps out of every surface that is
 * not a gateway adapter.
 */
interface PaymentMethodDirectory
{
    /**
     * Every method this customer has had, attached ones first, then by age.
     * Detached ones stay in the list with their date: "the card we charged
     * last month is gone" is exactly what support gets asked.
     *
     * @return list<PaymentMethodSummary>
     */
    public function of(string $customerId): array;
}

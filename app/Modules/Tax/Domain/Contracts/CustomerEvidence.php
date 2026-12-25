<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain\Contracts;

use App\Modules\Tax\Domain\Evidence;

/**
 * Where the customer is, as far as the system has been told (specifikáció 11.2).
 *
 * One gatherer for every reader: the tax decision on a document and the price
 * resolver both ask here, so the two cannot come to believe different things
 * about the same customer.
 */
interface CustomerEvidence
{
    /**
     * The billing address's country first, then what is independent of the
     * customer's own word — the card's issuing country, the country the
     * mandate was accepted from. Empty when there is no usable billing country.
     *
     * @return list<Evidence>
     */
    public function gather(string $customerId): array;
}

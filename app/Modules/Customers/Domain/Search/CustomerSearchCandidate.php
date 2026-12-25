<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Search;

/**
 * An index's answer: WHICH customer, never what to show.
 *
 * The caller reads the customer back through the bound tenant and world —
 * the name, the e-mail and whether the customer still exists come from
 * Postgres. The index is a finder, not a source of truth. `cardLabel` is the
 * one thing taken from it, when the match was a card: brand and last four.
 */
final readonly class CustomerSearchCandidate
{
    public function __construct(
        public string $id,
        public ?string $cardLabel = null,
    ) {}
}

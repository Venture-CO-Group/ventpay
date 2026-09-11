<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/**
 * A customer, as other modules refer to one.
 *
 * Deliberately thin: a subscription needs the id and the billing currency, and
 * nothing else about a person should travel further than it has to.
 */
final readonly class CustomerRef
{
    public function __construct(
        public string $id,
        public string $name,
        public ?string $externalRef = null,
    ) {}
}

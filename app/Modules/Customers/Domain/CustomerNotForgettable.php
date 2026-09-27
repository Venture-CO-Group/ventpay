<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use RuntimeException;

/**
 * A customer who cannot be forgotten yet, and why.
 *
 * Not a refusal of the request — a statement of what has to happen first. A
 * live subscription would be invoiced next month to a name that no longer
 * exists, and an unsettled document would be collected from somebody the
 * system can no longer identify.
 */
final class CustomerNotForgettable extends RuntimeException
{
    public static function liveSubscription(string $customerId): self
    {
        return new self("Customer {$customerId} still has a live subscription; end it before forgetting the customer.");
    }

    public static function unsettledDocuments(string $customerId, int $count): self
    {
        return new self("Customer {$customerId} has {$count} unsettled billing document(s); settle, void or write them off first.");
    }

    public static function unissuedInvoices(string $customerId, int $count): self
    {
        return new self("Customer {$customerId} has {$count} invoice(s) not yet issued; issue or abandon them first.");
    }
}

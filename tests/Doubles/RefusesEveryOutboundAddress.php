<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use InvalidArgumentException;

/**
 * The address guard, refusing — for the test that the guard runs at DELIVERY
 * and not only at registration.
 *
 * That second check exists because a name registered while it pointed
 * somewhere public can be repointed at 127.0.0.1 afterwards, and the endpoint
 * row does not change at all. Swapping the guard after the row is written is
 * the same thing happening.
 */
final readonly class RefusesEveryOutboundAddress implements OutboundAddresses
{
    public function assertDeliverable(string $url): void
    {
        throw new InvalidArgumentException("Refusing {$url} for this test.");
    }

    public function pinFor(string $url): ?string
    {
        throw new InvalidArgumentException("Refusing {$url} for this test.");
    }
}

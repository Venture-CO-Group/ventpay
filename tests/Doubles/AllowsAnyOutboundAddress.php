<?php

declare(strict_types=1);

namespace Tests\Doubles;

use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;

/**
 * The address guard, stood down for tests about something else.
 *
 * The delivery tests are about ladders, signatures and idempotency, and none
 * of those should depend on a DNS lookup — a resolver that is slow, or a
 * network that is absent, would make them flake for reasons that have nothing
 * to do with what they measure. The guard itself is tested directly in
 * `tests/Feature/Webhooks/OutboundAddressTest.php`, against literal addresses,
 * where no lookup is needed at all.
 */
final readonly class AllowsAnyOutboundAddress implements OutboundAddresses
{
    public function assertDeliverable(string $url): void {}

    // No pin: the test's fake HTTP client resolves nothing.
    public function pinFor(string $url): ?string
    {
        return null;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * `start()`'s fast-fail (owner decision, 2026-10-01): `$customerRefPrefix`
 * is already held by a LIVE `service_clients` row — `ServiceClients::
 * prefixIsLive()` — so writing even the `integration_setups` row would be
 * doomed the moment step 4 tried to register a client on it.
 *
 * Distinct from `SetupPrefixTaken`, which is about TWO IN-FLIGHT SETUPS of
 * this module's own table; this is about an already-LIVE family application
 * outside the wizard entirely (registered by a previous wizard run that
 * completed, or by hand).
 */
final class PrefixHeldByLiveClient extends RuntimeException implements Conflict
{
    public static function create(): self
    {
        return new self('That customer_ref prefix is already held by a live service client in this tenant.');
    }

    public function problemType(): string
    {
        return 'integration-setup-prefix-held-by-live-client';
    }
}

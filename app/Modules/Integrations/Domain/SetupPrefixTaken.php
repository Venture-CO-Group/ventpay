<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Two in-flight setups of the same tenant naming the same
 * `customer_ref_prefix` (`integration_setups_tenant_prefix_unique`) — the
 * same shape `Identity\Domain\CustomerRefPrefixTaken` is for
 * `service_clients` itself, one step earlier: a wizard started twice for the
 * same app-prefix before either reaches step 4.
 *
 * The message never echoes the prefix back, for the same reason
 * `DatabaseServiceClients::assertValidPrefix()`'s own refusal does not.
 */
final class SetupPrefixTaken extends RuntimeException implements Conflict
{
    public static function create(): self
    {
        return new self('That customer_ref prefix is already claimed by another in-flight integration setup in this tenant.');
    }

    public function problemType(): string
    {
        return 'integration-setup-prefix-taken';
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * What one provider says about a key before it is stored (ADR 0014 7.): its
 * shape and world, and — from the provider — whose it is. Provider-specific
 * knowledge (key prefixes, the identity read) stays in the provider's adapter.
 */
interface GatewayCredentialPolicy
{
    /**
     * @param  string  $externalAccountId  the provider account the gateway account is recorded as
     *
     * @throws CredentialRejected
     */
    public function check(Secret $candidate, Mode $world, string $externalAccountId): void;
}

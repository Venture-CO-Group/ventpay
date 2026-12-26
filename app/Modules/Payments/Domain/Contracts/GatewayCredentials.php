<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\CredentialStatus;
use App\Modules\Platform\Domain\Secrets\Secret;

/**
 * A gateway account's own credential, entered by the owner and held sealed
 * (ADR 0014). Write-only: nothing here returns a value, a hash or a length.
 */
interface GatewayCredentials
{
    public const API_KEY = 'api_key';

    /**
     * Seals the key for the bound world's account, after the provider has
     * confirmed it belongs to that account, and runs the connection test with it.
     *
     * @return ConnectionOutcome the connection test's answer, already recorded on the account
     *
     * @throws CredentialRejected  a code, never the key
     * @throws \InvalidArgumentException  no such account in this tenant and world, or no reason
     */
    public function replace(string $accountId, string $slot, Secret $secret, string $reason): ConnectionOutcome;

    /**
     * Deletes the stored key. The account is left WITHOUT a credential: it does
     * not fall back to the environment key, which may be another account's.
     */
    public function remove(string $accountId, string $reason): void;

    /**
     * The credential status of every account of the bound tenant, both worlds, by account id. Readable by whoever
     * may see the connectors screen: it holds no value.
     *
     * @return array<string, CredentialStatus>
     */
    public function statuses(): array;
}

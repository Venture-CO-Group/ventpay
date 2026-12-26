<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\CredentialStatus;
use App\Modules\Platform\Domain\Secrets\Secret;

/**
 * An invoicer account's own agent key, entered by the owner and held sealed
 * (ADR 0014). Write-only: nothing here returns a value, a hash or a length.
 */
interface InvoicerCredentials
{
    public const AGENT_KEY = 'agent_key';

    /**
     * @return ConnectionOutcome the connection test's answer when the account is the active one; NotConfigured when it was not run
     *
     * @throws CredentialRejected  a code, never the key
     * @throws \InvalidArgumentException  no such account in this tenant and world, or no reason
     */
    public function replace(string $accountId, string $slot, Secret $secret, string $reason): ConnectionOutcome;

    /** Deletes the stored key; the account is left WITHOUT a credential (no fall-back to the environment key). */
    public function remove(string $accountId, string $reason): void;

    /**
     * The credential status of every account of the bound tenant, both worlds, by account id. Readable by whoever
     * may see the connectors screen: it holds no value.
     *
     * @return array<string, CredentialStatus>
     */
    public function statuses(): array;
}

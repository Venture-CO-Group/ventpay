<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * Which provider account this tenant pays through, and whether the credential
 * we hold matches it.
 *
 * The table exists to make one disaster detectable: a test key pointed at a
 * live account, or a live key pointed at a test one. That only works if
 * something actually compares them, so this is where the comparison lives —
 * recording the account and never reading it back would have been a table that
 * documents an intention.
 *
 * It holds no secret. Until `@venture/kms` is live the credential comes from
 * the environment, one set per deployment (HUMAN-QUEUE #22); this class knows
 * which account that credential claims to be for.
 */
final class GatewayAccounts
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
    ) {}

    /**
     * Refuses to go on if the configured credential and the recorded account
     * disagree about live mode.
     *
     * Before any call, not after: a live charge made with a test key fails
     * harmlessly, but a *test* charge made with a live key takes real money
     * from a real customer, and no amount of later reconciliation gives it
     * back without a refund and an apology.
     */
    public function assertUsable(string $provider, bool $credentialIsLive): void
    {
        // Read before the query, not inside the error message: unbound, the
        // context throws on its own, and TenantContextMissing arriving from
        // the middle of a string hides which check was running.
        $tenantId = $this->tenants->id();

        // The account of the bound world (ADR 0004 §11): a tenant has one per
        // provider per world, and a test call must never find the live one.
        $world = $this->tenants->mode();

        $account = $this->database->connection()
            ->table('gateway_accounts')
            ->where('provider', $provider)
            ->where('livemode', $world->isLive())
            ->first();

        if ($account === null) {
            throw new RuntimeException(
                "Tenant {$tenantId} has no {$provider} account on record for the {$world->value} world, so "
                .'there is nothing to check the configured credential against.'
            );
        }

        if ((bool) $account->livemode !== $credentialIsLive) {
            $recorded = $account->livemode ? 'live' : 'test';
            $configured = $credentialIsLive ? 'live' : 'test';

            throw new RuntimeException(
                "The configured {$provider} credential is a {$configured} key and the account on record "
                ."({$account->external_account_id}) is a {$recorded} account. A test charge against a "
                .'live account takes real money.'
            );
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayConnectionTest;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use RuntimeException;

final readonly class DatabaseGatewayConnectionTest implements GatewayConnectionTest
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private GatewayFactory $gateways,
    ) {}

    public function run(string $accountId): ConnectionOutcome
    {
        $this->authorization->require('finance', 'gateway_account.connection_test');

        // The bound world's account only, as the switch does: the test goes
        // out with the bound world's credential, so a test-world session must
        // not record a result on the live account.
        $row = $this->database->connection()->table('gateway_accounts')
            ->where('id', $accountId)
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first(['id', 'provider']);

        if ($row === null) {
            throw new InvalidArgumentException("No gateway account {$accountId} in this tenant and world.");
        }

        // The account's own provider (owner decision, 2026-11-01: a tenant may
        // hold accounts of several). One whose adapter cannot be built here —
        // no credential, or the live switch off for a live-only adapter — has
        // nothing to test with, and says so rather than failing.
        try {
            $outcome = $this->gateways->make((string) $row->provider)->checkConnection();
        } catch (RuntimeException) {
            $outcome = ConnectionOutcome::NotConfigured;
        }

        $now = Date::now();

        $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update(array_filter([
            // `verified_at` keeps its meaning: the last time the provider
            // answered. A failed test must not overwrite it.
            'verified_at' => $outcome->isOk() ? $now : null,
            'last_checked_at' => $now,
            'last_check_outcome' => $outcome->value,
            'updated_at' => $now,
        ], static fn (mixed $v): bool => $v !== null));

        $this->audit->record(
            action: 'gateway_account.connection_tested',
            resourceType: 'gateway_account',
            resourceId: $accountId,
            actor: $this->actors->actor(),
            changes: ['provider' => (string) $row->provider, 'outcome' => $outcome->value],
        );

        return $outcome;
    }
}

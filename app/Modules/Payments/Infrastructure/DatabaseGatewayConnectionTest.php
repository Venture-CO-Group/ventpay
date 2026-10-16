<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayConnectionTest;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final readonly class DatabaseGatewayConnectionTest implements GatewayConnectionTest
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private PaymentGateway $gateway,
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

        // The deployment talks to one provider; an account of another one has
        // no credential here to test with.
        $outcome = (string) $row->provider === (string) Config::get('ventpay.payments.driver')
            ? $this->gateway->checkConnection()
            : ConnectionOutcome::NotConfigured;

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

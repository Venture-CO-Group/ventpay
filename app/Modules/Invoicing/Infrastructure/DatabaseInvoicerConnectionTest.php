<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\InvoicerConnectionTest;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use RuntimeException;

final readonly class DatabaseInvoicerConnectionTest implements InvoicerConnectionTest
{
    /** A reference no document ever carries: the query asks, and creates nothing. */
    private const PROBE_KEY = 'ventpay-connection-test';

    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Invoicer $invoicer,
    ) {}

    public function run(string $accountId): ConnectionOutcome
    {
        $this->authorization->require('finance', 'invoicer_account.connection_test');

        $row = $this->database->connection()->table('invoicer_accounts')
            ->where('id', $accountId)
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first(['id', 'provider']);

        if ($row === null) {
            throw new InvalidArgumentException("No invoicer account {$accountId} in this tenant and world.");
        }

        $outcome = $this->probe((string) $row->provider);
        $now = Date::now();

        $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)->update(array_filter([
            'verified_at' => $outcome->isOk() ? $now : null,
            'last_checked_at' => $now,
            'last_check_outcome' => $outcome->value,
            'updated_at' => $now,
        ], static fn (mixed $v): bool => $v !== null));

        $this->audit->record(
            action: 'invoicer_account.connection_tested',
            resourceType: 'invoicer_account',
            resourceId: $accountId,
            actor: $this->actors->actor(),
            changes: ['provider' => (string) $row->provider, 'outcome' => $outcome->value],
        );

        return $outcome;
    }

    private function probe(string $provider): ConnectionOutcome
    {
        if ($provider !== InvoicerFactory::driverFor($this->tenants->mode())) {
            return ConnectionOutcome::NotConfigured;
        }

        try {
            // Null ("no such document") and a document are both ANSWERS; only
            // an outage or a refusal is not.
            $this->invoicer->findByExternalKey(self::PROBE_KEY);

            return ConnectionOutcome::Ok;
        } catch (InvoicerRejected) {
            return ConnectionOutcome::AuthFailed;
        } catch (InvoicerUnavailable) {
            return ConnectionOutcome::Unavailable;
        } catch (RuntimeException) {
            return ConnectionOutcome::NotConfigured;
        }
    }
}

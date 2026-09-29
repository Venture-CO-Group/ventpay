<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountSwitch;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final readonly class DatabaseInvoicerAccountSwitch implements InvoicerAccountSwitch
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function activate(string $accountId, string $reason): void
    {
        $this->authorization->require('owner', 'invoicer_account.activate');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Switching the invoicer account needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($accountId, $reason): void {
            // Every account of the tenant, locked: two owners switching at once
            // must not leave two active or none.
            $accounts = $this->database->connection()->table('invoicer_accounts')->lockForUpdate()->get(['id', 'provider', 'active']);
            $target = $accounts->firstWhere('id', $accountId);

            if ($target === null) {
                throw new InvalidArgumentException("No invoicer account {$accountId} in this tenant.");
            }

            // The adapter and its credential are the deployment's, not the
            // account's, until `@venture/kms` holds per-account secrets
            // (HUMAN-QUEUE #22): an account of another provider would have its
            // documents issued through the wrong one.
            $driver = (string) Config::get('ventpay.invoicing.driver', 'null');

            if ((string) $target->provider !== $driver) {
                throw new InvalidArgumentException(sprintf(
                    'Invoicer account %s is a %s account and this deployment issues through %s; switching providers needs the configuration and per-account credentials (HUMAN-QUEUE #22).',
                    $accountId,
                    (string) $target->provider,
                    $driver,
                ));
            }

            if ((bool) $target->active) {
                return;
            }

            $previous = $accounts->firstWhere('active', true);
            $now = Date::now();

            // Off first: at most one active account is an index, and the order
            // is what keeps this transaction on the right side of it.
            $this->database->connection()->table('invoicer_accounts')->where('active', true)->update(['active' => false, 'updated_at' => $now]);
            $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)->update(['active' => true, 'updated_at' => $now]);

            $this->audit->record(
                action: 'invoicer_account.activated',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: [
                    'previous' => $previous === null ? null : (string) $previous->id,
                    'reason' => $reason,
                ],
            );
        });
    }
}

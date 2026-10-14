<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicerAccountSwitch;
use App\Modules\Invoicing\Domain\InvoicerAccountSwitchForbidden;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final readonly class DatabaseInvoicerAccountSwitch implements InvoicerAccountSwitch
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Reasons $reasons,
        private TenantContext $tenants,
    ) {}

    public function activate(string $accountId, string $reason): void
    {
        $this->authorization->require('owner', 'invoicer_account.activate');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Switching the invoicer account needs a reason.');
        }

        // The adapter and its credential are the deployment's, not the
        // account's, until `@venture/kms` holds per-account secrets
        // (HUMAN-QUEUE #22).
        // Per world (ADR 0004 §11): the account and the driver it must match
        // are those of the bound world.
        $live = $this->tenants->mode()->isLive();
        $driver = InvoicerFactory::driverFor($this->tenants->mode());

        $this->database->connection()->transaction(function () use ($accountId, $reason, $driver, $live): void {
            // Every account of the tenant, locked: two owners switching at once
            // must not leave two active or none.
            $accounts = $this->database->connection()->table('invoicer_accounts')->where('livemode', $live)->lockForUpdate()->get(['id', 'provider', 'active']);
            $target = $accounts->firstWhere('id', $accountId);

            if ($target === null) {
                throw new InvalidArgumentException("No invoicer account {$accountId} in this tenant.");
            }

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

            // HUMAN-QUEUE #95 (a), owner decision 2026-10-01 (PR #101
            // review, SHOULD 6): forbidden for a REAL provider only when
            // this IS a switch — an active account already exists, and
            // this would move away from it. A real provider's credential is
            // one per install, so every row of that provider issues through
            // the exact same credential; moving which row is "active" would
            // only move which row ventPay calls active, not reach a
            // different account at the provider. The FIRST activation, with
            // no active account yet, is not a switch — there is nothing to
            // misattribute away from — so it is allowed even on a real
            // provider; the null driver stays the only exception once an
            // account IS already active.
            // Moving off a NULL account is not a switch between two rows of
            // one credential: it is the first real account taking over (A3).
            if ($driver !== 'null' && $previous !== null && (string) $previous->provider !== 'null') {
                throw InvoicerAccountSwitchForbidden::untilPerAccountCredentials($driver);
            }

            $now = Date::now();

            // Off first: at most one active account is an index, and the order
            // is what keeps this transaction on the right side of it.
            $this->database->connection()->table('invoicer_accounts')->where('livemode', $live)->where('active', true)->update(['active' => false, 'updated_at' => $now]);
            $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)->update(['active' => true, 'updated_at' => $now]);

            // The reference only (HUMAN-QUEUE #95 c) — same shape as the
            // dunning override and the gateway stop/resume: the text lives in
            // `reasons`, pruned on its own retention, never in this
            // append-only trail.
            $reasonRef = $this->reasons->store('invoicer_account', $accountId, 'invoicer_account.activated', $reason);

            $this->audit->record(
                action: 'invoicer_account.activated',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: [
                    'previous' => $previous === null ? null : (string) $previous->id,
                    'reason_ref' => $reasonRef,
                ],
            );
        });
    }
}

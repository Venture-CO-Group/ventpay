<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

final readonly class DatabaseGatewayAccountSwitch implements GatewayAccountSwitch
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Reasons $reasons,
        private GatewayFactory $gateways,
    ) {}

    public function stopNewCharges(string $accountId, string $reason): void
    {
        $this->move($accountId, $reason, stop: true);
    }

    public function resumeNewCharges(string $accountId, string $reason): void
    {
        $this->move($accountId, $reason, stop: false);
    }

    public function activate(string $accountId, string $reason): void
    {
        $this->authorization->require('owner', 'gateway_account.activate');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Choosing the gateway needs a reason.');
        }

        $live = $this->tenants->mode()->isLive();

        $this->database->connection()->transaction(function () use ($accountId, $reason, $live): void {
            // Every account of the tenant's world, locked: two owners choosing
            // at once must not leave two active, and the partial unique index
            // would refuse the second anyway.
            $accounts = $this->database->connection()->table('gateway_accounts')
                ->where('livemode', $live)->lockForUpdate()->get(['id', 'provider', 'active', 'new_charges_stopped_at']);
            $target = $accounts->firstWhere('id', $accountId);

            if ($target === null) {
                throw new InvalidArgumentException("No gateway account {$accountId} in this tenant and world.");
            }

            if ((bool) $target->active) {
                return;
            }

            // Only a gateway that can take the money: an account switched off
            // for new charges, or one whose adapter cannot be built here (no
            // credential for this world, the live switch off), would leave
            // every new charge and new card of the tenant refused.
            if ($target->new_charges_stopped_at !== null) {
                throw new InvalidArgumentException("Gateway account {$accountId} takes no new charges; resume it first.");
            }

            try {
                $this->gateways->make((string) $target->provider)->assertUsable();
            } catch (RuntimeException) {
                throw new InvalidArgumentException("The {$target->provider} gateway cannot charge in this world here (credential, live switch or account).");
            }

            $previous = $accounts->firstWhere('active', true);
            $now = Date::now();

            // Off first: at most one active row is an index, and this order
            // keeps the transaction on the right side of it.
            $this->database->connection()->table('gateway_accounts')->where('livemode', $live)->where('active', true)
                ->update(['active' => false, 'updated_at' => $now]);
            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)
                ->update(['active' => true, 'updated_at' => $now]);

            $reasonRef = $this->reasons->store('gateway_account', $accountId, 'gateway_account.activated', $reason);

            $this->audit->record(
                action: 'gateway_account.activated',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: [
                    'provider' => (string) $target->provider,
                    'previous' => $previous === null ? null : (string) $previous->id,
                    'previous_provider' => $previous === null ? null : (string) $previous->provider,
                    'reason_ref' => $reasonRef,
                ],
            );
        });
    }

    private function move(string $accountId, string $reason, bool $stop): void
    {
        $this->authorization->require('owner', $stop ? 'gateway_account.stop_new_charges' : 'gateway_account.resume_new_charges');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Switching a gateway account needs a reason.');
        }

        $this->database->connection()->transaction(function () use ($accountId, $reason, $stop): void {
            // The bound world's account only (ADR 0004 §11, U2c review): the table
            // is not policy-filtered, so a test-world session must not reach
            // the live account by its id.
            $row = $this->database->connection()->table('gateway_accounts')->where('id', $accountId)
                ->where('livemode', $this->tenants->mode()->isLive())->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No gateway account {$accountId} in this tenant.");
            }

            if (($row->new_charges_stopped_at !== null) === $stop) {
                // Already where it was asked to be: a retry, or two owners at
                // once. Nothing moves, and nothing is audited twice.
                return;
            }

            $now = Date::now();
            $action = $stop ? 'gateway_account.new_charges_stopped' : 'gateway_account.new_charges_resumed';

            // The reference only, on the row as in the trail (#108 (a), #95 c):
            // the text lives in `reasons`, pruned on its own retention.
            $reasonRef = $this->reasons->store('gateway_account', $accountId, $action, $reason);

            // The reference only — the old text column is gone (#108).
            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update([
                'new_charges_stopped_at' => $stop ? $now : null,
                'new_charges_stopped_reason_ref' => $stop ? $reasonRef : null,
                'updated_at' => $now,
            ]);

            // The history (HUMAN-QUEUE #95 b, e): one row per event, never
            // updated — `DatabaseGatewayStopHistory` pairs them back into
            // intervals on read. Written only on an ACTUAL transition (the
            // early return above already caught the retry and the race), so
            // this never doubles up either.
            $this->database->connection()->table('gateway_account_stops')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'gateway_account_id' => $accountId,
                'event' => $stop ? 'stopped' : 'resumed',
                'occurred_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // The same reference in the append-only trail (HUMAN-QUEUE #95 c),
            // never the text.

            $this->audit->record(
                action: $action,
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['provider' => (string) $row->provider, 'reason_ref' => $reasonRef],
            );
        });
    }
}

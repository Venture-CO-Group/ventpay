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

final readonly class DatabaseGatewayAccountSwitch implements GatewayAccountSwitch
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Reasons $reasons,
    ) {}

    public function stopNewCharges(string $accountId, string $reason): void
    {
        $this->move($accountId, $reason, stop: true);
    }

    public function resumeNewCharges(string $accountId, string $reason): void
    {
        $this->move($accountId, $reason, stop: false);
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

            // The old text column (#108 (a)) is being emptied and dropped, so
            // this release must work with and without it: cleared only when a
            // stop from before the reference still holds text — the row's
            // CHECK wants the two empty together — and never named otherwise.
            $legacyText = property_exists($row, 'new_charges_stopped_reason') && $row->new_charges_stopped_reason !== null
                ? ['new_charges_stopped_reason' => null]
                : [];

            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update([
                'new_charges_stopped_at' => $stop ? $now : null,
                ...$legacyText,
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

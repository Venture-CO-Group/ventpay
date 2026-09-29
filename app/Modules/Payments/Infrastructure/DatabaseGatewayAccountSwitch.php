<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

final readonly class DatabaseGatewayAccountSwitch implements GatewayAccountSwitch
{
    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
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
            $row = $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No gateway account {$accountId} in this tenant.");
            }

            if (($row->new_charges_stopped_at !== null) === $stop) {
                // Already where it was asked to be: a retry, or two owners at
                // once. Nothing moves, and nothing is audited twice.
                return;
            }

            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update([
                'new_charges_stopped_at' => $stop ? Date::now() : null,
                'new_charges_stopped_reason' => $stop ? $reason : null,
                'updated_at' => Date::now(),
            ]);

            $this->audit->record(
                action: $stop ? 'gateway_account.new_charges_stopped' : 'gateway_account.new_charges_resumed',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['provider' => (string) $row->provider, 'reason' => $reason],
            );
        });
    }
}

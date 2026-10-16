<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Domain\Contracts\AdminNotifications;
use App\Modules\Platform\Domain\Outbox\OutboxAlarmRaised;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An outbox alarm becomes a bell notification.
 *
 * The alarm is raised INSIDE the transaction of the state change it describes,
 * so this must never throw out of it: the insert runs in its own savepoint
 * (a failed statement would otherwise poison the whole transaction) and a
 * failure is logged — the log line the alarm already wrote is still there.
 */
final readonly class RaiseAlarmNotification
{
    public function __construct(
        private AdminNotifications $notifications,
        private DatabaseManager $database,
    ) {}

    public function handle(OutboxAlarmRaised $alarm): void
    {
        try {
            $this->database->connection()->transaction(
                fn () => $this->notifications->raise($alarm->name, $alarm->outboxEventId),
            );
        } catch (Throwable $e) {
            Log::warning('An admin notification could not be written for an outbox alarm.', [
                'event' => $alarm->name,
                'outbox_event_id' => $alarm->outboxEventId,
                'exception' => $e::class,
            ]);
        }
    }
}

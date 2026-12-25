<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Admin\Application\Realtime\NotificationBroadcast;
use App\Modules\Admin\Application\Realtime\RealtimeSettings;
use App\Modules\Admin\Domain\Contracts\AdminNotifications;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxAlarmRaised;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * An outbox alarm becomes a bell notification — and, with Reverb on, a nudge
 * to the open bells of its tenant and world (M7.2).
 *
 * The alarm is raised INSIDE the transaction of the state change it describes,
 * so this must never throw out of it: the insert runs in its own savepoint
 * (a failed statement would otherwise poison the whole transaction) and a
 * failure is logged — the log line the alarm already wrote is still there.
 * The announcement is a second, separate guard: the notification row is the
 * truth and the bell polls it, so a broadcast that cannot be handed over
 * costs the live update and nothing else.
 */
final readonly class RaiseAlarmNotification
{
    public function __construct(
        private AdminNotifications $notifications,
        private DatabaseManager $database,
        private TenantContext $tenants,
        private RealtimeSettings $realtime,
    ) {}

    public function handle(OutboxAlarmRaised $alarm): void
    {
        try {
            $id = $this->database->connection()->transaction(
                fn () => $this->notifications->raise($alarm->name, $alarm->outboxEventId),
            );
        } catch (Throwable $e) {
            Log::warning('An admin notification could not be written for an outbox alarm.', [
                'event' => $alarm->name,
                'outbox_event_id' => $alarm->outboxEventId,
                'exception' => $e::class,
            ]);

            return;
        }

        // Realtime off: nothing to announce, and no queue job for nobody.
        if ($id === null || ! $this->realtime->enabled()) {
            return;
        }

        $event = new NotificationBroadcast(
            $id,
            $this->tenants->id(),
            $this->tenants->mode(),
            $alarm->name,
            Date::now()->toIso8601String(),
        );

        // After the caller's transaction commits — and OURS to guard. Laravel's own
        // `$afterCommit` would run the queue push in the root transaction's callbacks,
        // outside any try/catch here: a Redis failure would throw out of the caller's
        // `DB::transaction()` AFTER it committed and skip the callbacks behind it. Run
        // at once when there is no transaction; dropped with it on a rollback.
        $this->database->connection()->afterCommit(function () use ($event, $id, $alarm): void {
            try {
                // `broadcast()`, not `event()`: this is a nudge to an open screen, not a
                // domain event (those go through the outbox, and a contract test holds
                // the line). The row it announces is already written; losing the nudge
                // costs one poll interval.
                broadcast($event);
            } catch (Throwable $e) {
                Log::warning('An admin notification could not be announced in realtime.', [
                    'event' => $alarm->name,
                    'notification_id' => $id,
                    'exception' => $e::class,
                ]);
            }
        });
    }
}

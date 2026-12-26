<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application\Realtime;

use App\Modules\Admin\Domain\Realtime\AdminChannel;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

/**
 * "A notification was raised" — announced to the bell of one tenant and world.
 *
 * WHAT IT CARRIES is an id, the alarm's kind (a name from the fixed alarm list,
 * never free text) and a time. The viewer's own screen says it in words, in the
 * viewer's language, from the same catalogue the bell already uses: the
 * broadcast has no payload of the underlying event, no customer, no amount and
 * no address — by construction, not by filtering, because nothing else is ever
 * put in the constructor. The unread count is not carried either: the client
 * asks for it (the list is the truth, the broadcast is a nudge).
 *
 * AFTER COMMIT, by the raiser: the alarm is raised inside the transaction of the
 * state change it describes; announcing it before that commits could announce a
 * rollback. Queued on `default`, so a slow or dead Reverb never holds the request.
 */
final class NotificationBroadcast implements ShouldBroadcast
{
    // Deliberately not Laravel's own after-commit flag: the raiser defers the dispatch itself
    // (RaiseAlarmNotification), inside its own guard.
    public bool $afterCommit = false;

    public function __construct(
        public readonly string $notificationId,
        public readonly string $tenantId,
        public readonly Mode $mode,
        public readonly string $kind,
        public readonly string $at,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel((new AdminChannel($this->tenantId, $this->mode))->name())];
    }

    public function broadcastAs(): string
    {
        return 'notification.raised';
    }

    public function broadcastQueue(): string
    {
        return 'default';
    }

    /**
     * @return array{id: string, kind: string, at: string}
     */
    public function broadcastWith(): array
    {
        return ['id' => $this->notificationId, 'kind' => $this->kind, 'at' => $this->at];
    }
}

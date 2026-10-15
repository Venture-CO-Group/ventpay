<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Domain\AdminNotification;
use App\Modules\Admin\Domain\Contracts\AdminNotifications;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/**
 * The notification center's three calls (U3): the list, polled by the bell,
 * and the two writes behind "mark read" and "mark all read".
 *
 * ANY ADMIN ROLE reads and marks (`readonly` and above): an alarm is a
 * question for whoever is looking, and marking it seen changes no money and
 * no customer. It is still a write, so it carries an Idempotency-Key, is
 * bound to the session's tenant and world, and is audited — by id and count,
 * never by anything free-text.
 *
 * The list carries the alarm's KIND, a timestamp and the read flag. The
 * words are the screen's, in the viewer's language.
 */
final class NotificationsController
{
    private const LIST_LIMIT = 20;

    public function __construct(
        private readonly AdminNotifications $notifications,
        private readonly AuditLog $audit,
        private readonly CurrentActor $actors,
    ) {}

    public function index(AdminScope $scope): JsonResponse
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return response()->json(['unread' => 0, 'notifications' => []]);
        }

        return $scope->forTenant($tenantId, fn (): JsonResponse => response()->json([
            'unread' => $this->notifications->unreadCount(),
            'notifications' => array_map(fn (AdminNotification $n): array => [
                'id' => $n->id,
                'kind' => $n->kind,
                'at' => $n->at->toIso8601String(),
                'read' => $n->read,
            ], $this->notifications->recent(self::LIST_LIMIT)),
        ]));
    }

    /**
     * The tenant and the world are bound by `admin.tenant` on the route.
     */
    public function read(string $notification): Response
    {
        abort_unless($this->notifications->markRead($notification), 404);

        $this->audit->record('admin_notification.read', 'admin_notification', $notification, $this->actors->actor());

        return response()->noContent();
    }

    public function readAll(): Response
    {
        $count = $this->notifications->markAllRead();

        if ($count > 0) {
            $this->audit->record('admin_notification.read_all', 'admin_notification', null, $this->actors->actor(), ['count' => $count]);
        }

        return response()->noContent();
    }
}

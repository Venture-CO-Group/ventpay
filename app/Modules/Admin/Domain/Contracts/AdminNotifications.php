<?php

declare(strict_types=1);

namespace App\Modules\Admin\Domain\Contracts;

use App\Modules\Admin\Domain\AdminNotification;

/**
 * The operator's bell: notifications of the bound tenant and mode.
 *
 * Row level security is the scope — there is no tenant argument anywhere.
 */
interface AdminNotifications
{
    /**
     * One notification per source event: a repeat of the same `$sourceId`
     * is a no-op. Returns the new notification's id, or null when no row
     * was written.
     */
    public function raise(string $kind, ?string $sourceId): ?string;

    /**
     * Newest first.
     *
     * @return list<AdminNotification>
     */
    public function recent(int $limit): array;

    public function unreadCount(): int;

    /**
     * Mark one read. The FIRST time stamps it; later calls change nothing.
     * False when there is no such notification here (another tenant's, the
     * other world's and a made-up id are indistinguishable).
     */
    public function markRead(string $id): bool;

    /**
     * @return int how many were unread
     */
    public function markAllRead(): int;
}

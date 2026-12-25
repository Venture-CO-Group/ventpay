<?php

declare(strict_types=1);

namespace App\Modules\Admin\Infrastructure;

use App\Modules\Admin\Domain\AdminNotification;
use App\Modules\Admin\Domain\Contracts\AdminNotifications;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * `admin_notifications`, under the tenant and mode policies: no predicate
 * here, and the `livemode` column fills from the bound world.
 */
final readonly class DatabaseAdminNotifications implements AdminNotifications
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function raise(string $kind, ?string $sourceId): ?string
    {
        $now = Date::now();
        $id = (string) Str::uuid();

        // ON CONFLICT DO NOTHING against the partial unique index: a repeat
        // delivery is not an error, and in Postgres an error would poison
        // the transaction the alarm shares with the state change.
        $written = $this->database->connection()->affectingStatement(
            'insert into admin_notifications (id, tenant_id, kind, source_id, created_at, updated_at)
             values (?, ?, ?, ?, ?, ?)
             on conflict (tenant_id, livemode, kind, source_id) where source_id is not null do nothing',
            [$id, $this->tenants->id(), $kind, $sourceId, $now, $now],
        );

        return $written === 1 ? $id : null;
    }

    public function recent(int $limit): array
    {
        return $this->table()
            ->select(['id', 'kind', 'created_at', 'read_at'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))->get()
            ->map(fn (object $row): AdminNotification => new AdminNotification(
                id: (string) $row->id,
                kind: (string) $row->kind,
                at: CarbonImmutable::parse((string) $row->created_at),
                read: $row->read_at !== null,
            ))
            ->all();
    }

    public function unreadCount(): int
    {
        return $this->table()->whereNull('read_at')->count();
    }

    public function markRead(string $id): bool
    {
        if (! Str::isUuid($id)) {
            return false;
        }

        if (! $this->table()->where('id', $id)->exists()) {
            return false;
        }

        $this->table()->where('id', $id)->whereNull('read_at')
            ->update(['read_at' => Date::now(), 'updated_at' => Date::now()]);

        return true;
    }

    public function markAllRead(): int
    {
        return $this->table()->whereNull('read_at')
            ->update(['read_at' => Date::now(), 'updated_at' => Date::now()]);
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('admin_notifications');
    }
}

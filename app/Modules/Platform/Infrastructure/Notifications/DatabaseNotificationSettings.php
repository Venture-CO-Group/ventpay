<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Notifications;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\NotificationCatalogue;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class DatabaseNotificationSettings implements NotificationSettings
{
    public function __construct(
        private DatabaseManager $database,
        private NotificationCatalogue $catalogue,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
    ) {}

    public function isEnabled(string $event): bool
    {
        return $this->stored()[$event] ?? true;
    }

    public function stored(): array
    {
        $stored = [];

        foreach ($this->database->connection()->table('notification_settings')->get(['event', 'enabled']) as $row) {
            $stored[(string) $row->event] = (bool) $row->enabled;
        }

        return $stored;
    }

    public function set(string $event, bool $enabled): void
    {
        $this->authorization->require('owner', 'notification_settings.set');

        if ($this->catalogue->find($event) === null) {
            throw new InvalidArgumentException("No customer notification {$event}.");
        }

        $this->database->connection()->transaction(function () use ($event, $enabled): void {
            $before = $this->isEnabled($event);
            $now = Date::now();

            $this->database->connection()->table('notification_settings')->upsert([[
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'livemode' => $this->tenants->mode()->isLive(),
                'event' => $event,
                'enabled' => $enabled,
                'created_at' => $now,
                'updated_at' => $now,
            ]], ['tenant_id', 'livemode', 'event'], ['enabled', 'updated_at']);

            $this->audit->recordChange(
                'notification_settings.changed',
                'notification_setting',
                $event,
                $this->actors->actor(),
                ['enabled' => $before],
                ['enabled' => $enabled],
            );
        });
    }
}

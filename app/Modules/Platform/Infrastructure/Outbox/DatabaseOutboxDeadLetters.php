<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\OutboxDeadLetters;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final readonly class DatabaseOutboxDeadLetters implements OutboxDeadLetters
{
    public function __construct(
        private DatabaseManager $database,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function list(int $limit = 100): array
    {
        return $this->table()
            ->whereNotNull('dead_lettered_at')
            ->whereNull('published_at')
            ->orderBy('sequence')
            ->limit(max(1, $limit))
            ->get(['id', 'name', 'attempts', 'last_error_type', 'dead_lettered_at'])
            ->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'name' => (string) $row->name,
                'attempts' => (int) $row->attempts,
                'last_error_type' => $row->last_error_type === null ? null : (string) $row->last_error_type,
                'dead_lettered_at' => (string) $row->dead_lettered_at,
            ])
            ->values()
            ->all();
    }

    public function replay(string $eventId): bool
    {
        if (! Str::isUuid($eventId)) {
            return false;
        }

        return $this->database->connection()->transaction(function () use ($eventId): bool {
            $row = $this->table()
                ->where('id', $eventId)
                ->whereNotNull('dead_lettered_at')
                ->whereNull('published_at')
                ->lockForUpdate()
                ->first(['id', 'name', 'attempts']);

            if ($row === null) {
                return false;
            }

            $this->table()->where('id', $eventId)->update([
                'dead_lettered_at' => null,
                'attempts' => 0,
                'available_at' => null,
                'updated_at' => Date::now(),
            ]);

            // Who sent it back, and when: a replay can book and deliver again.
            $this->audit->record('outbox_event.replayed', 'outbox_event', $eventId, $this->actors->actor(), [
                'event' => (string) $row->name,
                'attempts_before' => (int) $row->attempts,
            ]);

            return true;
        });
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('outbox_events');
    }
}

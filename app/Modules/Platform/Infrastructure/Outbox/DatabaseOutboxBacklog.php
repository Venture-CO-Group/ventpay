<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\OutboxBacklog;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

final readonly class DatabaseOutboxBacklog implements OutboxBacklog
{
    public function __construct(private DatabaseManager $database) {}

    public function holds(string $eventName, string $payloadKey, string $value): bool
    {
        if (preg_match('/^[a-z_]+$/', $payloadKey) !== 1) {
            // The key goes into a JSON path; nothing but a field name belongs there.
            throw new InvalidArgumentException("'{$payloadKey}' is not a payload field name.");
        }

        // Tenant-scoped by row level security on the application connection.
        return $this->database->connection()->table('outbox_events')
            ->where('name', $eventName)
            ->whereNull('published_at')
            ->whereRaw('payload->>? = ?', [$payloadKey, $value])
            ->exists();
    }
}

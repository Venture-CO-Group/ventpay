<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\OutboxLookup;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

final readonly class DatabaseOutboxLookup implements OutboxLookup
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
    ) {}

    public function idsFor(string $eventName, string $payloadKey, string $value): array
    {
        if (preg_match('/^[a-z_]+$/', $payloadKey) !== 1) {
            // The key goes into a JSON path; nothing but a field name belongs there.
            throw new InvalidArgumentException("'{$payloadKey}' is not a payload field name.");
        }

        /** @var list<string> $ids */
        $ids = $this->database->connection()->table('outbox_events')
            // Tenant-scoped by row level security on the application
            // connection, and said again: an owner-side caller must not read
            // another tenant's events.
            ->where('tenant_id', $this->tenants->id())
            ->where('name', $eventName)
            ->whereRaw('payload->>? = ?', [$payloadKey, $value])
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();

        return $ids;
    }
}

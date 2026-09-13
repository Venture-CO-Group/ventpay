<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final class DatabaseOutbox implements Outbox
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Trace $trace,
    ) {}

    public function record(OutboxEvent $event): void
    {
        $this->insert($event, null);
    }

    public function recordOnce(OutboxEvent $event, string $dedupeKey): bool
    {
        try {
            // Nested, so the unique violation takes back only this insert. A
            // violation poisons the whole transaction in Postgres, and this
            // one shares its transaction with the state change it describes —
            // losing that would undo the very thing the event announces.
            $this->database->connection()->transaction(fn () => $this->insert($event, $dedupeKey));
        } catch (UniqueConstraintViolationException) {
            // Already announced. The index is what decides that, not a read
            // before the write: two workers finishing the same interrupted
            // settlement is exactly when this matters.
            return false;
        }

        return true;
    }

    private function insert(OutboxEvent $event, ?string $dedupeKey): void
    {
        $this->database->connection()->table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
            'dedupe_key' => $dedupeKey,
            'tenant_id' => $this->tenants->id(),
            'name' => $event->name,
            // Substitute rather than fail: this insert shares the transaction
            // with the state change, so a stray latin-1 byte from a provider
            // webhook would otherwise roll back the whole operation.
            'payload' => (string) json_encode($event->payload, JSON_INVALID_UTF8_SUBSTITUTE),
            'trace_id' => $this->trace->id(),
            'created_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);
    }
}

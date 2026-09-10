<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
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
        $this->database->connection()->table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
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

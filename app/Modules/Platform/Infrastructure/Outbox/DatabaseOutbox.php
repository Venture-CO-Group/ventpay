<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Outbox;

use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Http\Problem\Problem;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final class DatabaseOutbox implements Outbox
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
    ) {}

    public function record(OutboxEvent $event): void
    {
        $this->database->connection()->table('outbox_events')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'name' => $event->name,
            'payload' => (string) json_encode($event->payload),
            'trace_id' => Problem::traceId(),
            'created_at' => Date::now(),
            'updated_at' => Date::now(),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Audit;

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Audit\AuditRedaction;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Trace;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

final class DatabaseAuditLog implements AuditLog
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly Trace $trace,
    ) {}

    /**
     * @param  array<string, mixed>|null  $changes
     */
    public function record(
        string $action,
        string $resourceType,
        ?string $resourceId,
        AuditActor $actor,
        ?array $changes = null,
    ): void {
        $this->database->connection()->table('audit_logs')->insert([
            'id' => (string) Str::uuid(),
            // From the bound context, not from the caller: an audit row that
            // can name its own tenant is not an audit row.
            'tenant_id' => $this->tenants->id(),
            // The world the act happened in (ADR 0004): from the bound
            // context, like the tenant.
            'livemode' => $this->tenants->mode()->isLive(),
            'actor_type' => $actor->type,
            'actor_id' => $actor->id,
            'action' => $action,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            // Refused at the boundary rather than trusted: this row cannot be
            // deleted by the application, ever.
            'changes' => $changes === null
                ? null
                : (string) json_encode(AuditRedaction::apply($changes), JSON_INVALID_UTF8_SUBSTITUTE),
            'actor_country' => $actor->country,
            'trace_id' => $this->trace->id(),
            'created_at' => Date::now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordChange(
        string $action,
        string $resourceType,
        ?string $resourceId,
        AuditActor $actor,
        array $before,
        array $after,
    ): void {
        $changes = [];

        foreach ($after as $field => $value) {
            $previous = $before[$field] ?? null;

            if ($previous !== $value) {
                $changes[$field] = [$previous, $value];
            }
        }

        foreach ($before as $field => $value) {
            if (! array_key_exists($field, $after)) {
                $changes[$field] = [$value, null];
            }
        }

        if ($changes === []) {
            return;
        }

        $this->record($action, $resourceType, $resourceId, $actor, $changes);
    }
}

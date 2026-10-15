<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Audit;

use App\Modules\Platform\Domain\Audit\AuditEntry;
use App\Modules\Platform\Domain\Audit\AuditPage;
use App\Modules\Platform\Domain\Audit\AuditRedaction;
use App\Modules\Platform\Domain\Contracts\AuditTrail;
use App\Modules\Platform\Domain\Paging\SequenceCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

/**
 * The trail, newest first, on the application connection.
 *
 * Row level security scopes it to the bound tenant (the grant on
 * `audit_logs` is `select, insert` and nothing else — nobody here could
 * change a row even by mistake). No tenant predicate is written out, as in
 * every other browse: a test asserts an unbound connection sees nothing.
 */
final readonly class DatabaseAuditTrail implements AuditTrail
{
    public function __construct(private DatabaseManager $database) {}

    public function page(
        ?string $cursor = null,
        int $limit = 25,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $actorId = null,
        ?string $action = null,
        ?string $resourceKind = null,
    ): AuditPage {
        $limit = max(1, min($limit, 100));

        // BY `sequence`, the trail's own order — NOT `(created_at, id)`,
        // which the first version used. One request writes all its rows at
        // one frozen clock reading, so the timestamp ties and the random uuid
        // decided: a request's writes came back shuffled, on the screen whose
        // job is to say what happened in what order. `(tenant_id, sequence)`
        // is already indexed (`add_audit_log_sequence`).
        $query = $this->database->connection()->table('audit_logs')
            ->orderByDesc('sequence')
            ->limit($limit + 1);

        if ($resourceType !== null && $resourceId !== null) {
            $query->where('resource_type', $resourceType)->where('resource_id', $resourceId);
        }

        // "Rows before this one", because the list runs backwards. Bound as
        // an integer: `SequenceCursor` lets through nothing else.
        if ($actorId !== null) {
            $query->where('actor_id', $actorId);
        }

        if ($action !== null) {
            $query->where('action', $action);
        }

        // A resource KIND alone — the whole history of a type, not of one
        // record. The id-bound form above wins when both are given.
        if ($resourceKind !== null && ($resourceType === null || $resourceId === null)) {
            $query->where('resource_type', $resourceKind);
        }

        $before = SequenceCursor::decode($cursor);

        if ($before !== null) {
            $query->where('sequence', '<', $before->sequence);
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new AuditPage(
            entries: array_map(fn (object $row): AuditEntry => $this->toEntry($row), $rows),
            nextCursor: $hasMore && $last !== null
                ? SequenceCursor::at((int) $last->sequence)->encode()
                : null,
        );
    }

    private function toEntry(object $row): AuditEntry
    {
        $changes = null;

        if ($row->changes !== null) {
            $decoded = json_decode((string) $row->changes, true);

            // Redacted AGAIN — and ONLY redacted (`redact()`, not `apply()`).
            // This is the only place a rule added after a row was written can
            // still keep its value off a screen; shortening it again here is
            // what once emptied the whole page (see `AuditRedaction::redact`).
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $changes = AuditRedaction::redact($decoded);
            }
        }

        return new AuditEntry(
            id: (string) $row->id,
            at: Carbon::parse((string) $row->created_at),
            actorType: (string) $row->actor_type,
            actorId: $row->actor_id === null ? null : (string) $row->actor_id,
            actorCountry: $row->actor_country === null ? null : (string) $row->actor_country,
            action: (string) $row->action,
            resourceType: (string) $row->resource_type,
            resourceId: $row->resource_id === null ? null : (string) $row->resource_id,
            changes: $changes,
            traceId: $row->trace_id === null ? null : (string) $row->trace_id,
        );
    }
}

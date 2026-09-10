<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Audit\AuditActor;

/**
 * The audit trail. Append-only, and enforced by the database grant rather than
 * by anyone remembering not to update it.
 */
interface AuditLog
{
    /**
     * @param  array<string, mixed>|null  $changes
     */
    public function record(
        string $action,
        string $resourceType,
        ?string $resourceId,
        AuditActor $actor,
        ?array $changes = null,
    ): void;

    /**
     * Records only what actually changed between two states, and nothing when
     * nothing did — a "nothing changed" row is noise in a trail someone will
     * one day read under pressure.
     *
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
    ): void;
}

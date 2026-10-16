<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Audit\AuditPage;

/**
 * The audit trail, read — for the admin screen.
 *
 * SEPARATE FROM `AuditLog`, which every module writes through. Most modules
 * must be able to record; almost none should be able to read the whole
 * trail back, and one interface for both would hand every writer the reader.
 */
interface AuditTrail
{
    /**
     * Entries NEWEST FIRST — by the trail's `sequence`, not its timestamp,
     * which one request shares across all its rows — paged downwards.
     *
     * The changes are redacted AGAIN on the way out, with the same rule the
     * writer applies (`AuditRedaction`). The trail is append-only for eight
     * years, so a value written before a field name joined the forbidden list
     * cannot be removed — this read is the one place a newer rule can still
     * reach it.
     *
     * @param  string|null  $cursor  a `SequenceCursor` token; anything malformed starts from the newest
     * @param  string|null  $resourceType  with `$resourceId`, one object's history
     * @param  string|null  $actorId  only this actor's writes (the pseudonymous id, as recorded)
     * @param  string|null  $action  only this exact action, `customer.updated` say
     * @param  string|null  $resourceKind  only writes to this kind of resource, whatever record
     */
    public function page(
        ?string $cursor = null,
        int $limit = 25,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $actorId = null,
        ?string $action = null,
        ?string $resourceKind = null,
    ): AuditPage;
}

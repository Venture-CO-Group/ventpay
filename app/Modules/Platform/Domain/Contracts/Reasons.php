<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * The home for a free-text reason an administrator typed (HUMAN-QUEUE #72,
 * #95 c): stored here, never in `AuditLog`, so it can be pruned on its own
 * schedule without touching the append-only, sometimes hash-chained trail.
 *
 * An audit entry keeps only the id `store()` returns — `reason_ref` — never
 * the text itself. `find()` answers that reference back into text, or null
 * once the reason has been pruned; the caller's job is to show "reason
 * deleted", never to treat null as an error.
 */
interface Reasons
{
    /**
     * The CLOSED list of `changes` keys that name a `reasons` row (security
     * review, PR #105 follow-up). A suffix check alone (`str_ends_with($key,
     * '_ref')`) also catches a field like `customer.created`'s own
     * `external_ref` — an entirely different module's identifier, never a
     * lookup into this table — and would show "reason deleted" under it on
     * every single customer audit entry. Grown here, in the one place both
     * the backend (`AuditController`) and the frontend (`Audit.vue`'s own
     * label map, kept in sync by `RefLabelKeysMatchReasonsTest`) read from.
     *
     * @var list<string>
     */
    public const REF_KEYS = ['reason_ref', 'requested_by_ref', 'read_by_ref'];

    /**
     * @param  string  $subjectType  what kind of thing the reason is about, e.g. 'dunning_process'
     * @param  string  $subjectId  that thing's id, for a human reading the row directly — never the lookup key
     * @param  string  $action  the write this reason belongs to, matching the audit entry's own `action`
     * @param  string  $text  what the administrator wrote, verbatim
     * @return string the id to record as the audit entry's `reason_ref`
     */
    public function store(string $subjectType, string $subjectId, string $action, string $text): string;

    /**
     * The text behind a `reason_ref`, or null when it is not a reason this
     * tenant can see — pruned, or never written.
     */
    public function find(string $id): ?string;

    /**
     * The same answer as calling `find()` once per id, in one query — for a
     * page of audit entries, each of which may carry its own `reason_ref`,
     * `requested_by_ref`, `read_by_ref` or the like. A missing key means
     * exactly what a `find()` of that id alone would: pruned, or never
     * written.
     *
     * @param  list<string>  $ids
     * @return array<string, string> only the ids this tenant can still see
     */
    public function findMany(array $ids): array;
}

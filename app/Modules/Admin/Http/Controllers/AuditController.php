<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Audit\AuditEntry;
use App\Modules\Platform\Domain\Contracts\AuditTrail;
use App\Modules\Platform\Domain\Contracts\Reasons;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The audit trail (specifikáció 20.1, 11): every write, who, when, what
 * changed.
 *
 * `admin` AND ABOVE, set on the route. This is the widest view the system
 * has — customer data changes, connector changes, everything — so it gets
 * the strictest role any screen so far asks for.
 *
 * THE CHANGES GO OUT AS RECORDED, redacted. An `amount_minor` in a diff is
 * shown as the integer it is, with its field name: this is the record, not a
 * figure the front end formats or computes with.
 *
 * ONE EXCEPTION: `refs` (HUMAN-QUEUE #72, #95 c; coordinator SHOULD 4).
 * `changes` may carry one or more of `Reasons::REF_KEYS` — `reason_ref` for a
 * dunning override or a gateway stop/resume, `requested_by_ref` for a webhook
 * endpoint's prefix change, `read_by_ref` for its signing key being read —
 * and every one of those ids goes out AS RECORDED, unresolved, same as every
 * other field. `refs` is a SIBLING the screen reads beside `changes`: for
 * each of THOSE keys present on the entry, the text `Reasons::findMany()`
 * still has for that id, or null once it has been pruned past
 * `ventpay.retention.reason_days` — the screen shows "reason deleted" for
 * that case, never an error. The list is CLOSED, not "any key ending in
 * `_ref`": a suffix check alone also matches `customer.created`'s own
 * `external_ref`, which never points into `reasons` (security review, PR
 * #105 follow-up).
 *
 * ONE QUERY FOR THE WHOLE PAGE, not one per entry: every `*_ref` id on the
 * page is collected first, `Reasons::findMany()` is called once, and each
 * entry's `refs` is built from that single result.
 */
final class AuditController
{
    public function __invoke(Request $request, AdminScope $scope, AuditTrail $trail, Reasons $reasons): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Audit', ['tenant' => null, 'entries' => []]);
        }

        $type = $this->filterValue($request->query('resourceType'));
        $id = $this->filterValue($request->query('resourceId'));

        // Both or neither. A type alone would list every write to every
        // customer, which is the unfiltered trail with a misleading heading.
        if ($type === null || $id === null) {
            [$type, $id] = [null, null];
        }

        $actor = $this->filterValue($request->query('actor'));
        $action = $this->filterValue($request->query('action'));
        $kind = $this->filterValue($request->query('resource'));

        [$page, $entries] = $scope->forTenant($tenantId, function () use ($trail, $request, $type, $id, $reasons, $actor, $action, $kind): array {
            $page = $trail->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: PageSize::from($request->query('limit')),
                resourceType: $type,
                resourceId: $id,
                actorId: $actor,
                action: $action,
                resourceKind: $kind,
            );

            $refsPerEntry = array_map(fn (AuditEntry $entry): array => $this->refKeysOf($entry), $page->entries);

            $allIds = array_values(array_unique(array_merge([], ...$refsPerEntry)));
            $texts = $allIds === [] ? [] : $reasons->findMany($allIds);

            $entries = array_map(fn (AuditEntry $entry, array $refKeys): array => [
                'id' => $entry->id,
                'at' => $entry->at->toIso8601String(),
                'actorType' => $entry->actorType,
                'actorId' => $entry->actorId,
                'actorCountry' => $entry->actorCountry,
                'action' => $entry->action,
                'resourceType' => $entry->resourceType,
                'resourceId' => $entry->resourceId,
                'changes' => $entry->changes,
                'traceId' => $entry->traceId,
                'refs' => array_map(fn (string $refId): ?string => $texts[$refId] ?? null, $refKeys),
            ], $page->entries, $refsPerEntry);

            return [$page, $entries];
        });

        return Inertia::render('Audit', [
            'tenant' => $tenantId,
            'filter' => $type === null ? null : ['resourceType' => $type, 'resourceId' => $id],
            'filters' => ['actor' => $actor, 'action' => $action, 'resource' => $kind],
            'entries' => $entries,
            'nextCursor' => $page->nextCursor,
        ]);
    }

    /**
     * This entry's reference keys, each mapped to the id it names — `['reason_ref'
     * => '…']`, say. `changes` is already a flat, one-level map for every
     * caller that writes one (`AuditLog::record()`'s own signature), so a
     * shallow scan is all this needs; nothing nests a reference key inside a
     * sub-array.
     *
     * `Reasons::REF_KEYS`, the CLOSED list — not "any key ending in `_ref`"
     * (security review, PR #105 follow-up). A suffix check alone also
     * matches `customer.created`'s own `external_ref`, a `Customers`-module
     * identifier that never points into `reasons`, and would have shown
     * "reason deleted" under it on every customer audit entry.
     *
     * @return array<string, string>
     */
    private function refKeysOf(AuditEntry $entry): array
    {
        if ($entry->changes === null) {
            return [];
        }

        $refs = [];

        foreach (Reasons::REF_KEYS as $field) {
            $value = $entry->changes[$field] ?? null;

            if (is_string($value)) {
                $refs[$field] = $value;
            }
        }

        return $refs;
    }

    /**
     * A filter value that may be sent to Postgres — or null.
     *
     * THE FIRST VERSION CHECKED ONLY THAT IT WAS A NON-EMPTY STRING, and the
     * review sent `%FF%0A…`: Postgres rejected the byte as UTF-8, the
     * exception carried the bound value into the log with its newline intact,
     * and a line of the sender's choosing reached ventSec's SIEM. The
     * cursor's bug, one parameter over — and a GET, so an administrator
     * clicking an outside link sends it for them.
     *
     * Valid UTF-8, no control characters (which covers NUL and every line
     * break), at most the column's 255 characters. Anything else is treated
     * as no filter, and the screen then does not claim to be filtering.
     */
    private function filterValue(mixed $value): ?string
    {
        if (! is_string($value) || $value === '' || ! mb_check_encoding($value, 'UTF-8')) {
            return null;
        }

        if (mb_strlen($value) > 255 || preg_match('/\p{Cc}/u', $value) === 1) {
            return null;
        }

        return $value;
    }
}

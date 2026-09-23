<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Platform\Domain\Audit\AuditEntry;
use App\Modules\Platform\Domain\Contracts\AuditTrail;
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
 */
final class AuditController
{
    public function __invoke(Request $request, AdminScope $scope, AuditTrail $trail): Response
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

        $page = $scope->forTenant($tenantId, fn () => $trail->page(
            cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
            limit: PageSize::from($request->query('limit')),
            resourceType: $type,
            resourceId: $id,
        ));

        return Inertia::render('Audit', [
            'tenant' => $tenantId,
            'filter' => $type === null ? null : ['resourceType' => $type, 'resourceId' => $id],
            'entries' => array_map(fn (AuditEntry $entry): array => [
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
            ], $page->entries),
            'nextCursor' => $page->nextCursor,
        ]);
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

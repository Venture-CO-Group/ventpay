<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Application\ListPageExtras;
use App\Modules\Admin\Http\Requests\ListQueryRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Platform\Domain\Contracts\Tenants;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dunning list (specifikáció 20.1, 7): campaigns in progress and their
 * schedule. `finance` and above.
 *
 * READ ONLY. The specification also lists overriding a campaign; that is a
 * write that moves money — the admin surface's first — and gets its own
 * packet with its own idempotency, audit and role decision.
 */
final class DunningController
{
    public function __invoke(ListQueryRequest $request, AdminScope $scope, DunningBrowse $dunning, CustomerBrowse $customers, Tenants $tenants, ListPageExtras $extras): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Dunning', ['tenant' => null, 'processes' => [], ...$extras->none()]);
        }

        $criteria = $request->criteria();
        $state = DunningState::tryFrom((string) $criteria->state);

        [$page, $names, $tz] = $scope->forTenant($tenantId, function () use ($dunning, $customers, $criteria, $state, $tenants): array {
            $page = $dunning->page(
                cursor: $criteria->cursor,
                limit: $criteria->limit,
                state: $state,
                filter: $criteria->filter,
            );

            return [$page, $customers->namesOf(array_map(fn (DunningProcess $p): string => $p->customerId, $page->processes)), $tenants->timezone()];
        });

        return Inertia::render('Dunning', [
            'tenant' => $tenantId,
            'state' => $state?->value,
            'processes' => array_map(fn (DunningProcess $process): array => [
                'id' => $process->id,
                'billingDocumentId' => $process->billingDocumentId,
                'customerId' => $process->customerId,
                'customerName' => $names[$process->customerId] ?? null,
                'state' => $process->state,
                'attempts' => $process->attempts,
                'plannedAttempts' => $dunning->plannedAttempts($process),
                'nextAttemptAt' => $process->nextAttemptAt?->copy()->setTimezone($tz)->toIso8601String(),
                'lastFailureCode' => $process->lastFailureCode,
                'startedAt' => $process->startedAt->toDateString(),
                'endedAt' => $process->endedAt?->toDateString(),
            ], $page->processes),
            'nextCursor' => $page->nextCursor,
            ...$extras->for($criteria, $tenantId, $request->subject()),
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningState;
use Illuminate\Http\Request;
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
    public function __invoke(Request $request, AdminScope $scope, DunningBrowse $dunning, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        if ($tenantId === null) {
            return Inertia::render('Dunning', ['tenant' => null, 'processes' => []]);
        }

        $wanted = $request->query('state');
        $state = is_string($wanted) ? DunningState::tryFrom($wanted) : null;

        [$page, $names] = $scope->forTenant($tenantId, function () use ($dunning, $customers, $request, $state): array {
            $page = $dunning->page(
                cursor: is_string($request->query('cursor')) ? $request->query('cursor') : null,
                limit: PageSize::from($request->query('limit')),
                state: $state,
            );

            return [$page, $customers->namesOf(array_map(fn (DunningProcess $p): string => $p->customerId, $page->processes))];
        });

        $planned = $dunning->plannedAttempts();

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
                'plannedAttempts' => $planned,
                'nextAttemptAt' => $process->nextAttemptAt?->toIso8601String(),
                'lastFailureCode' => $process->lastFailureCode,
                'startedAt' => $process->startedAt->toDateString(),
                'endedAt' => $process->endedAt?->toDateString(),
            ], $page->processes),
            'nextCursor' => $page->nextCursor,
        ]);
    }
}

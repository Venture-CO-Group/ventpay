<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningAttempt;
use App\Modules\Dunning\Domain\PlannedAttempt;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One dunning process: its attempts and its whole schedule, computed by the
 * same `DunningSchedule` that decides when the customer is charged. 404 for
 * anything that is not this tenant's process.
 */
final class DunningProcessController
{
    public function __invoke(string $process, AdminScope $scope, DunningBrowse $dunning, CustomerBrowse $customers): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $found = $scope->forTenant($tenantId, function () use ($process, $dunning, $customers): ?array {
            $ref = $dunning->detail($process);

            if ($ref === null) {
                return null;
            }

            return [
                'ref' => $ref,
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'attempts' => $dunning->attempts($ref->id),
                'schedule' => $dunning->schedule($ref),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];

        return Inertia::render('DunningProcess', [
            'tenant' => $tenantId,
            'process' => [
                'id' => $ref->id,
                'billingDocumentId' => $ref->billingDocumentId,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'state' => $ref->state,
                'attempts' => $ref->attempts,
                'nextAttemptAt' => $ref->nextAttemptAt?->toIso8601String(),
                'lastFailureCode' => $ref->lastFailureCode,
                'startedAt' => $ref->startedAt->toDateString(),
                'endedAt' => $ref->endedAt?->toDateString(),
            ],
            'attempts' => array_map(fn (DunningAttempt $a): array => [
                'attempt' => $a->attempt,
                'scheduledFor' => $a->scheduledFor->toIso8601String(),
                'attemptedAt' => $a->attemptedAt->toIso8601String(),
                'outcome' => $a->outcome->value,
                'failureCode' => $a->failureCode,
            ], $found['attempts']),
            'schedule' => array_map(fn (PlannedAttempt $p): array => [
                'attempt' => $p->attempt,
                'at' => $p->at->toIso8601String(),
                'done' => $p->done,
            ], $found['schedule']),
        ]);
    }
}

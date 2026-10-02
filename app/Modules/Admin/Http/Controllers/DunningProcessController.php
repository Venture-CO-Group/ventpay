<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Requests\DunningRescheduleRequest;
use App\Modules\Customers\Domain\Contracts\CustomerBrowse;
use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningAttempt;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\PlannedAttempt;
use App\Modules\Platform\Domain\Contracts\Tenants;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * One dunning process: its attempts and its whole schedule, computed by the
 * same `DunningSchedule` that decides when the customer is charged. 404 for
 * anything that is not this tenant's process.
 */
final class DunningProcessController
{
    public function __invoke(string $process, AdminScope $scope, DunningBrowse $dunning, CustomerBrowse $customers, Tenants $tenants): Response
    {
        $tenantId = $scope->sessionTenant();

        abort_if($tenantId === null, 404);

        $found = $scope->forTenant($tenantId, function () use ($process, $dunning, $customers, $tenants): ?array {
            $ref = $dunning->detail($process);

            if ($ref === null) {
                return null;
            }

            return [
                'ref' => $ref,
                'name' => $customers->namesOf([$ref->customerId])[$ref->customerId] ?? null,
                'attempts' => $dunning->attempts($ref->id),
                'schedule' => $dunning->schedule($ref),
                // Every moment on the page in the tenant's zone — the schedule
                // already was; the process and attempt times were UTC beside it.
                'tz' => $tenants->timezone(),
                // HUMAN-QUEUE #80 review (PR #100), (4): the reschedule form
                // disables itself on this, client-side, before the admin's
                // own `X-Inertia` request to the guarded route ever goes out.
                'offboarded' => $tenants->isOffboarded(),
            ];
        });

        abort_if($found === null, 404);

        $ref = $found['ref'];
        $tz = $found['tz'];

        return Inertia::render('DunningProcess', [
            'tenant' => $tenantId,
            'tenantOffboarded' => $found['offboarded'],
            'process' => [
                'id' => $ref->id,
                'billingDocumentId' => $ref->billingDocumentId,
                'customerId' => $ref->customerId,
                'customerName' => $found['name'],
                'state' => $ref->state,
                'attempts' => $ref->attempts,
                'nextAttemptAt' => $ref->nextAttemptAt?->copy()->setTimezone($tz)->toIso8601String(),
                'lastFailureCode' => $ref->lastFailureCode,
                'startedAt' => $ref->startedAt->toDateString(),
                'endedAt' => $ref->endedAt?->toDateString(),
            ],
            'attempts' => array_map(fn (DunningAttempt $a): array => [
                'attempt' => $a->attempt,
                'scheduledFor' => $a->scheduledFor->copy()->setTimezone($tz)->toIso8601String(),
                'attemptedAt' => $a->attemptedAt->copy()->setTimezone($tz)->toIso8601String(),
                'outcome' => $a->outcome->value,
                'failureCode' => $a->failureCode,
            ], $found['attempts']),
            // Which override the process takes — said here, with the same
            // states the write enforces, so the screen offers nothing the
            // write would refuse. A live claim still refuses at write time.
            // The override just done, as the write reported it (flashed once),
            // with the moment in the tenant's zone.
            'overridden' => self::overridden(session('overridden'), $tz),
            'overrides' => [
                'reschedule' => DunningProcess::canBeRescheduled($ref->state),
                'stop' => DunningProcess::canBeStopped($ref->state),
                'maxDaysAhead' => DunningRescheduleRequest::MAX_DAYS_AHEAD,
            ],
            'schedule' => array_map(fn (PlannedAttempt $p): array => [
                'step' => $p->step,
                'at' => $p->at?->copy()->setTimezone($tz)->toIso8601String(),
                'status' => $p->status->value,
            ], $found['schedule']),
        ]);
    }

    /**
     * @return array{action: string, at: string|null, moved: bool}|null
     */
    private static function overridden(mixed $flash, string $tz): ?array
    {
        if (! is_array($flash) || ! is_string($flash['action'] ?? null)) {
            return null;
        }

        $at = is_string($flash['at'] ?? null) ? Carbon::parse($flash['at'])->setTimezone($tz)->toIso8601String() : null;

        return ['action' => $flash['action'], 'at' => $at, 'moved' => (bool) ($flash['moved'] ?? false)];
    }
}

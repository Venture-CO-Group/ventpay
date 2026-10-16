<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Infrastructure;

use App\Modules\Dunning\Domain\Contracts\DunningBrowse;
use App\Modules\Dunning\Domain\DunningAttempt;
use App\Modules\Dunning\Domain\DunningAttemptOutcome;
use App\Modules\Dunning\Domain\DunningPage;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningSchedule;
use App\Modules\Dunning\Domain\DunningState;
use App\Modules\Dunning\Domain\PlannedAttempt;
use App\Modules\Dunning\Domain\ScheduleStepStatus;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Dunning for the admin screens, on the application connection under row
 * level security — an unbound connection sees nothing, and a test says so.
 */
final readonly class DatabaseDunningBrowse implements DunningBrowse
{
    public function __construct(
        private DatabaseManager $database,
        private Tenants $tenants,
        private DunningSchedule $schedule,
    ) {}

    public function page(?string $cursor = null, int $limit = 25, ?DunningState $state = null, ListFilter $filter = new ListFilter): DunningPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table('dunning_processes')->orderBy('created_at')->orderBy('id')->limit($limit + 1);

        if ($state !== null) {
            $query->where('state', $state->value);
        }

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new DunningPage(
            processes: array_map(fn (object $row): DunningProcess => DunningRows::process($row), $rows),
            nextCursor: $hasMore && $last !== null && $last->created_at !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function detail(string $processId): ?DunningProcess
    {
        if (! Str::isUuid($processId)) {
            return null;
        }

        $row = $this->table('dunning_processes')->where('id', $processId)->first();

        return $row === null ? null : DunningRows::process($row);
    }

    public function attempts(string $processId): array
    {
        if (! Str::isUuid($processId)) {
            return [];
        }

        // Named columns: the payment id the attempt created is ours, but the
        // screen has no use for it.
        return $this->table('dunning_attempts')
            ->select(['attempt', 'scheduled_for', 'attempted_at', 'outcome', 'failure_code'])
            ->where('dunning_process_id', $processId)
            ->orderBy('attempt')->orderBy('attempted_at')->get()
            ->map(fn (object $row): DunningAttempt => new DunningAttempt(
                attempt: (int) $row->attempt,
                scheduledFor: Carbon::parse((string) $row->scheduled_for),
                attemptedAt: Carbon::parse((string) $row->attempted_at),
                outcome: DunningAttemptOutcome::from((string) $row->outcome),
                failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
            ))->values()->all();
    }

    public function schedule(DunningProcess $process): array
    {
        $timezone = $this->tenants->timezone();
        $state = DunningState::from($process->state);

        // The moments the provider actually answered, in order — skipped and
        // deferred rows are not one of the customer's chances and do not
        // count, exactly as `attempts` does not count them.
        $answered = $this->table('dunning_attempts')
            ->where('dunning_process_id', $process->id)
            ->whereIn('outcome', [DunningAttemptOutcome::Succeeded->value, DunningAttemptOutcome::Failed->value])
            ->orderBy('attempted_at')->orderBy('id')
            ->pluck('attempted_at')
            ->map(fn (mixed $at): Carbon => Carbon::parse((string) $at))
            ->values()
            ->all();

        $planned = [];

        for ($step = 1; $step <= $this->plannedAttempts($process); $step++) {
            if ($step <= $process->attempts) {
                $planned[] = new PlannedAttempt($step, $answered[$step - 1] ?? null, ScheduleStepStatus::Done);

                continue;
            }

            if (! $state->isOpen()) {
                // Ended. Nothing more happens — because the customer paid, or
                // because the process gave up or was stopped.
                $planned[] = new PlannedAttempt(
                    $step,
                    null,
                    $state === DunningState::Recovered ? ScheduleStepStatus::NotNeeded : ScheduleStepStatus::Cancelled,
                );

                continue;
            }

            if ($state === DunningState::AwaitingCustomer) {
                $planned[] = new PlannedAttempt($step, null, ScheduleStepStatus::AwaitingCustomer);

                continue;
            }

            // Active. The next step is when the system will ACTUALLY try —
            // `next_attempt_at`, which a deferral or a conflict moves off the
            // nominal day. The ones after it are the nominal schedule.
            $planned[] = $step === $process->attempts + 1
                ? new PlannedAttempt($step, $process->nextAttemptAt, ScheduleStepStatus::Next)
                : new PlannedAttempt($step, $this->schedule->attemptAt($step, $process->startedAt, $timezone), ScheduleStepStatus::Planned);
        }

        // An active process always shows its next attempt. A schedule
        // shortened after the process started can stop the loop before step
        // `attempts + 1`, while the sweep will still charge at next_attempt_at.
        if ($state === DunningState::Active && $process->nextAttemptAt !== null
            && ! in_array(ScheduleStepStatus::Next, array_map(fn (PlannedAttempt $p): ScheduleStepStatus => $p->status, $planned), true)) {
            $planned[] = new PlannedAttempt($process->attempts + 1, $process->nextAttemptAt, ScheduleStepStatus::Next);
        }

        return $planned;
    }

    public function plannedAttempts(?DunningProcess $process = null): int
    {
        // Never fewer than the attempts already made: a schedule shortened
        // after a process started would otherwise read "attempt 3 of 2".
        return max($this->schedule->length(), $process === null ? 0 : $process->attempts);
    }

    public function openStepsFor(array $subscriptionIds): array
    {
        $ids = array_values(array_filter($subscriptionIds, fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        // MAX, grouped: a subscription can have several open processes (one
        // per document), and a bare pluck let whichever row came last win —
        // the review measured a 3rd-attempt dunning hidden behind a 0.
        /** @var array<string, int> $steps */
        $steps = $this->table('dunning_processes')
            ->selectRaw('subscription_id, max(attempts) as attempts')
            ->whereIn('subscription_id', $ids)
            ->whereIn('state', array_map(
                fn (DunningState $s): string => $s->value,
                array_values(array_filter(DunningState::cases(), fn (DunningState $s): bool => $s->isOpen())),
            ))
            ->groupBy('subscription_id')
            ->pluck('attempts', 'subscription_id')
            ->map(fn (mixed $n): int => (int) $n)
            ->all();

        return $steps;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}

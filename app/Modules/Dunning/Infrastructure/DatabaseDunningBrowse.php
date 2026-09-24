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
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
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

    public function page(?string $cursor = null, int $limit = 25, ?DunningState $state = null): DunningPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table('dunning_processes')->orderBy('created_at')->orderBy('id')->limit($limit + 1);

        if ($state !== null) {
            $query->where('state', $state->value);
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
        $planned = [];
        $timezone = $this->tenants->timezone();

        for ($attempt = 1; $attempt <= $this->plannedAttempts(); $attempt++) {
            $at = $this->schedule->attemptAt($attempt, $process->startedAt, $timezone);

            if ($at === null) {
                break;
            }

            $planned[] = new PlannedAttempt($attempt, $at, $attempt <= $process->attempts);
        }

        return $planned;
    }

    public function plannedAttempts(): int
    {
        return count((array) Config::get('ventpay.dunning.schedule_days', []));
    }

    public function openStepsFor(array $subscriptionIds): array
    {
        $ids = array_values(array_filter($subscriptionIds, fn (string $id): bool => Str::isUuid($id)));

        if ($ids === []) {
            return [];
        }

        /** @var array<string, int> $steps */
        $steps = $this->table('dunning_processes')
            ->whereIn('subscription_id', $ids)
            ->whereIn('state', array_map(
                fn (DunningState $s): string => $s->value,
                array_values(array_filter(DunningState::cases(), fn (DunningState $s): bool => $s->isOpen())),
            ))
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

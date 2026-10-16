<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Infrastructure;

use App\Modules\Dunning\Domain\Contracts\DunningFunnelQuery;
use App\Modules\Dunning\Domain\DunningFunnel;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

final readonly class DatabaseDunningFunnelQuery implements DunningFunnelQuery
{
    public function __construct(private DatabaseManager $database) {}

    public function between(Carbon $from, Carbon $to): DunningFunnel
    {
        // ONE query for the whole funnel: conditional counts, and the attempts
        // table as an EXISTS so a process with five attempts counts once.
        $row = $this->database->connection()
            ->table('dunning_processes as p')
            ->where('p.started_at', '>=', $from)
            ->where('p.started_at', '<', $to)
            ->selectRaw(
                "count(*) as entered,
                count(*) filter (where exists (
                    select 1 from dunning_attempts a where a.dunning_process_id = p.id
                )) as retried,
                count(*) filter (where p.state = 'recovered') as recovered,
                count(*) filter (where p.state in ('active', 'awaiting_customer')) as in_progress,
                count(*) filter (where p.state = 'exhausted') as exhausted,
                count(*) filter (where p.state = 'stopped') as stopped"
            )
            ->first();

        return new DunningFunnel(
            entered: (int) ($row->entered ?? 0),
            retried: (int) ($row->retried ?? 0),
            recovered: (int) ($row->recovered ?? 0),
            inProgress: (int) ($row->in_progress ?? 0),
            exhausted: (int) ($row->exhausted ?? 0),
            stopped: (int) ($row->stopped ?? 0),
        );
    }
}

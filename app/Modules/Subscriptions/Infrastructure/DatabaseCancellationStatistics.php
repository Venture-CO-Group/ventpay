<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure;

use App\Modules\Subscriptions\Domain\Cancellation\CancellationReason;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationStats;
use App\Modules\Subscriptions\Domain\Cancellation\CancellationStatsRow;
use App\Modules\Subscriptions\Domain\Contracts\CancellationStatistics;
use DateTimeInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

/**
 * The statistics Query (ADR 0009): counts, grouped in the database, under the
 * bound tenant and world. The customer's words are not read at all.
 */
final readonly class DatabaseCancellationStatistics implements CancellationStatistics
{
    public function __construct(private DatabaseManager $database) {}

    public function since(DateTimeInterface $from): CancellationStats
    {
        $since = Carbon::instance($from);
        $now = Carbon::now();

        $byReason = array_fill_keys(['none', ...array_map(fn (CancellationReason $r): string => $r->value, CancellationReason::cases())], 0);

        $reasons = $this->database->connection()->table('cancellation_requests')
            ->where('created_at', '>=', $since)
            ->where('outcome', 'cancelled')
            ->selectRaw("coalesce(reason_code, 'none') as code, count(*) as n")
            ->groupBy('code')
            ->get();

        foreach ($reasons as $row) {
            $byReason[(string) $row->code] = (int) $row->n;
        }

        $rows = $this->database->connection()->table('cancellation_requests')
            ->where('created_at', '>=', $since)
            ->selectRaw("to_char(created_at at time zone 'UTC', 'YYYY-MM') as month, plan_id")
            ->selectRaw("count(*) filter (where outcome = 'cancelled') as cancelled")
            // Offered and accepted on the hosted page only: that is where ventPay
            // knows an offer was SHOWN. A page withdrawn by a newer one was
            // never decided on and is not counted (PR #179 review).
            ->selectRaw("count(*) filter (where channel = 'hosted' and revoked_at is null and save_offer_id is not null and (outcome is not null or expires_at < ?)) as offered", [$now])
            ->selectRaw("count(*) filter (where channel = 'hosted' and outcome = 'offer_accepted') as accepted")
            // A consumer app's own screen: only the acceptance reaches ventPay,
            // never the showing — counted apart so it does not inflate the rate.
            ->selectRaw("count(*) filter (where channel <> 'hosted' and outcome = 'offer_accepted') as accepted_via_api")
            ->selectRaw("count(*) filter (where outcome = 'abandoned' or (outcome is null and revoked_at is null and expires_at < ?)) as abandoned", [$now])
            ->groupBy('month', 'plan_id')
            ->orderByDesc('month')
            ->orderBy('plan_id')
            ->get()
            ->map(fn (object $row): CancellationStatsRow => new CancellationStatsRow(
                month: (string) $row->month,
                planId: (string) $row->plan_id,
                cancelled: (int) $row->cancelled,
                offered: (int) $row->offered,
                accepted: (int) $row->accepted,
                acceptedViaApi: (int) $row->accepted_via_api,
                abandoned: (int) $row->abandoned,
            ))
            ->all();

        return new CancellationStats($byReason, $rows);
    }
}

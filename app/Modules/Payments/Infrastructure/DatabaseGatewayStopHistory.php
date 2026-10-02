<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\StopInterval;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

/**
 * Reads `gateway_account_stops` back into intervals (HUMAN-QUEUE #95 b, e).
 *
 * The table holds one row per EVENT, never one row per interval — pairing is
 * done here, not on write, so the write side stays a plain append (see the
 * migration's own note on why). Ordered per account, oldest first: a
 * `stopped` opens an interval, the next `resumed` for THAT account closes
 * it; one left open at the end of the stream is still in effect.
 */
final readonly class DatabaseGatewayStopHistory implements GatewayStopHistory
{
    public function __construct(
        private DatabaseManager $database,
    ) {}

    public function intervals(): array
    {
        $rows = $this->database->connection()->table('gateway_account_stops')
            ->orderBy('gateway_account_id')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get(['gateway_account_id', 'event', 'occurred_at']);

        /** @var array<string, Carbon> $open */
        $open = [];
        $intervals = [];

        foreach ($rows as $row) {
            $account = (string) $row->gateway_account_id;
            $occurredAt = Carbon::parse((string) $row->occurred_at);

            if ((string) $row->event === 'stopped') {
                // Two `stopped` rows in a row for the same account should not
                // happen — the domain service only ever writes one when the
                // account was not already stopped — but the later one wins
                // rather than this silently dropping it, if it ever did.
                $open[$account] = $occurredAt;

                continue;
            }

            if (array_key_exists($account, $open)) {
                $intervals[] = new StopInterval($open[$account], $occurredAt);
                unset($open[$account]);
            }
        }

        foreach ($open as $stoppedAt) {
            $intervals[] = new StopInterval($stoppedAt, null);
        }

        return $intervals;
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\StopInterval;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Reads `gateway_account_stops` back into intervals (HUMAN-QUEUE #95 b, e).
 *
 * The table holds one row per EVENT, never one row per interval — pairing is
 * done here, not on write, so the write side stays a plain append (see the
 * migration's own note on why). Ordered per account, oldest first BY
 * `(occurred_at, seq)` — `occurred_at` alone ties on a frozen clock or two
 * requests landing in the same second, and `seq` is the monotonic column that
 * exists exactly to break that tie (PR #101 review, SHOULD 3). A `stopped`
 * opens an interval, the next `resumed` for THAT account closes it; one left
 * open at the end of the stream is still in effect.
 *
 * FILTERED to the account(s) of the provider this deployment actually
 * charges through (PR #101 review, BLOCKING B2) — the same predicate
 * `DatabasePayments::takesNewCharges()` uses (`provider = ventpay.payments.driver`).
 * A stop on an account of a DIFFERENT provider never took this deployment's
 * money anywhere; counting it would extend (b)'s window and shorten (e)'s
 * ladder days for a stop that charging was never affected by.
 */
final readonly class DatabaseGatewayStopHistory implements GatewayStopHistory
{
    public function __construct(
        private DatabaseManager $database,
    ) {}

    public function intervals(): array
    {
        $rows = $this->database->connection()->table('gateway_account_stops as s')
            ->join('gateway_accounts as a', 'a.id', '=', 's.gateway_account_id')
            ->where('a.provider', $this->chargingProvider())
            ->orderBy('s.gateway_account_id')
            ->orderBy('s.occurred_at')
            ->orderBy('s.seq')
            ->get(['s.gateway_account_id', 's.event', 's.occurred_at']);

        /** @var array<string, Carbon> $open */
        $open = [];
        $intervals = [];

        foreach ($rows as $row) {
            $account = (string) $row->gateway_account_id;
            $occurredAt = Carbon::parse((string) $row->occurred_at);

            if ((string) $row->event === 'stopped') {
                if (array_key_exists($account, $open)) {
                    // Should not happen — the domain service only ever
                    // writes one `stopped` row while the account is not
                    // already stopped — but silently dropping the earlier
                    // one would hide a bug in the history rather than the
                    // interval it recorded. The later one wins; an operator
                    // reading the log finds out there are two.
                    Log::warning('ventPay gateway stop history found two stopped events in a row for one account.', [
                        'gateway_account_id' => $account,
                        'first_stopped_at' => $open[$account]->toIso8601String(),
                        'second_stopped_at' => $occurredAt->toIso8601String(),
                    ]);
                }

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

    /**
     * The same predicate `DatabasePayments::takesNewCharges()` uses, kept in
     * sync by hand rather than shared: the two read the same one `Config`
     * value, and a shared private helper between two unrelated
     * Infrastructure classes would be a coupling with nothing behind it.
     */
    private function chargingProvider(): string
    {
        return (string) Config::get('ventpay.payments.driver', 'null');
    }
}

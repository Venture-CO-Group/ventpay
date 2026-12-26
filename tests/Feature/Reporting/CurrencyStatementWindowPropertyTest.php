<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.11 review: the SQL window of `DatabaseCurrencyPositions` against an
 * INDEPENDENT integer reference computed in PHP from the raw rows.
 *
 * Random balanced entries at random instants, a good share of them exactly ON
 * the month boundaries (00:00 tenant-local, the second before and the second
 * after) of a non-UTC tenant (Europe/Budapest) across both DST changes of 2026.
 * A `<=` where a `<` belongs moves a boundary entry from one month to the
 * next, and this is the test that sees it. Fixed seeds, so a failure reproduces.
 */
const WINDOW_ZONE = 'Europe/Budapest';

/** @return list<array{from: Carbon, to: Carbon, label: string}> */
function window_months(): array
{
    $months = [];

    for ($m = 2; $m <= 12; $m++) {
        $period = new ReportPeriod(2026, $m, WINDOW_ZONE);
        $months[] = ['from' => $period->from, 'to' => $period->to, 'label' => $period->label()];
    }

    return $months;
}

function window_seed_world(object $test, int $seed): array
{
    mt_srand($seed);
    $months = window_months();
    $boundaries = [];

    foreach ($months as $month) {
        foreach ([-1, 0, 1] as $offset) {
            $boundaries[] = $month['from']->copy()->addSeconds($offset)->getTimestamp();
        }
    }

    $first = Carbon::create(2026, 1, 15, 0, 0, 0, 'UTC')->getTimestamp();
    $last = Carbon::create(2027, 1, 15, 0, 0, 0, 'UTC')->getTimestamp();
    $accounts = ['1100', '1200', '2100', '4100', '5100'];
    $currencies = ['HUF', 'EUR', 'USD'];
    $rows = [];

    for ($i = 0; $i < 70; $i++) {
        $at = mt_rand(0, 9) < 4 ? $boundaries[mt_rand(0, count($boundaries) - 1)] : mt_rand($first, $last);
        $currency = $currencies[mt_rand(0, 2)];
        $debit = $accounts[mt_rand(0, 4)];
        $credit = $accounts[mt_rand(0, 4)];

        if ($debit === $credit) {
            continue;
        }

        $amount = mt_rand(1, 5_000_000);
        // One debit, one or two credits: always balanced in the entry's currency.
        $split = mt_rand(0, 1) === 1 && $amount > 1 ? mt_rand(1, $amount - 1) : null;
        $creditLines = $split === null ? [[$credit, $amount]] : [[$credit, $split], [$accounts[mt_rand(0, 4)] === $debit ? '4900' : $accounts[mt_rand(0, 4)], $amount - $split]];
        $lines = [[$debit, $amount, 0], ...array_map(fn (array $c): array => [$c[0], 0, $c[1]], $creditLines)];

        $entry = (string) Str::uuid();
        DB::table('journal_entries')->insert([
            'id' => $entry, 'tenant_id' => $test->tenant->id, 'occurred_at' => Carbon::createFromTimestampUTC($at),
            'description' => 'window property', 'currency' => $currency, 'line_count' => count($lines), 'total_minor' => $amount,
            'manual' => false, 'created_by' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach ($lines as $n => [$account, $d, $c]) {
            DB::table('journal_lines')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $test->tenant->id, 'journal_entry_id' => $entry, 'line_number' => $n + 1,
                'account_code' => $account, 'debit_minor' => $d, 'credit_minor' => $c, 'currency' => $currency,
                'huf_amount_minor' => $d + $c, 'created_at' => now(),
            ]);
            $rows[] = ['at' => $at, 'currency' => $currency, 'account' => $account, 'debit' => $d, 'credit' => $c];
        }
    }

    return $rows;
}

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'window', 'name' => 'Window', 'timezone' => WINDOW_ZONE]);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

it('az SQL-ablak bitre egyezik a nyers sorokból számolt, független egész-szám referenciával, a hónaphatárokon is', function (int $seed) {
    $rows = window_seed_world($this, $seed);
    $statements = app(CurrencyStatements::class);
    $closings = [];

    foreach (window_months() as $k => $month) {
        $from = $month['from']->getTimestamp();
        $to = $month['to']->getTimestamp();

        // Reference: plain integers over the raw rows. Opening is everything strictly before `from`.
        $expected = [];
        foreach ($rows as $row) {
            if ($row['at'] >= $to) {
                continue;
            }

            $key = $row['currency'].'|'.$row['account'];
            $expected[$key] ??= [0, 0, 0];

            if ($row['at'] < $from) {
                $expected[$key][0] += $row['debit'] - $row['credit'];
            } else {
                $expected[$key][1] += $row['debit'];
                $expected[$key][2] += $row['credit'];
            }
        }
        $expected = array_filter($expected, fn (array $v): bool => $v[0] !== 0 || $v[1] !== 0 || $v[2] !== 0);
        ksort($expected);

        $bundle = $statements->forPeriod(new ReportPeriod(2026, $k + 2, WINDOW_ZONE));
        $actual = [];
        $nextClosings = [];

        foreach ($bundle->statements as $statement) {
            expect($statement->balances())->toBeTrue();

            foreach ($statement->lines as $line) {
                $key = $statement->currency->code.'|'.$line->account;
                $actual[$key] = [$line->opening->amountMinor, $line->debits->amountMinor, $line->credits->amountMinor];
                $nextClosings[$key] = $line->closing()->amountMinor;
            }
        }
        ksort($actual);

        expect($actual)->toBe($expected);

        // closing(k) = opening(k+1), key by key (a missing line is a zero balance).
        if ($k > 0) {
            foreach (array_unique([...array_keys($closings), ...array_keys($actual)]) as $key) {
                expect($actual[$key][0] ?? 0)->toBe($closings[$key] ?? 0);
            }
        }

        $closings = $nextClosings;
    }
})->with([1, 2, 3, 4, 5, 6]);

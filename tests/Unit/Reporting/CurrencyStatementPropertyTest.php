<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Statement\CurrencyStatement;
use App\Modules\Reporting\Domain\Statement\StatementLine;

/**
 * `.claude/rules/money.md`: property-based test on money code (M7.11).
 *
 * The promise of a bank-statement-like page: opening + movements = closing,
 * BIT-EXACT in every currency (HUF exponent 0, the rest 2), and one period's
 * closing is the next one's opening. A fixed seed, so a failure reproduces.
 */
function statement_currencies(): array
{
    return [new Currency('HUF', 0), new Currency('EUR', 2), new Currency('USD', 2), new Currency('GBP', 2)];
}

/**
 * Cumulative balance per account is the independent reference: integers, plain PHP.
 *
 * @return list<array{currency: Currency, periods: list<CurrencyStatement>, cumulative: list<array<string, int>>}>
 */
function statement_world(int $seed): array
{
    mt_srand($seed);
    $accounts = ['1100', '1200', '2100', '4100', '5100'];
    $worlds = [];

    foreach (statement_currencies() as $currency) {
        $cumulative = array_fill_keys($accounts, 0);
        $periods = [];
        $snapshots = [];

        for ($p = 0; $p < mt_rand(2, 6); $p++) {
            $lines = [];

            foreach ($accounts as $account) {
                $debit = mt_rand(0, 2) === 0 ? 0 : mt_rand(0, 9_000_000_000);
                $credit = mt_rand(0, 2) === 0 ? 0 : mt_rand(0, 9_000_000_000);

                $lines[] = new StatementLine(
                    $account, 'n', 'asset',
                    Money::of($cumulative[$account], $currency),
                    Money::of($debit, $currency),
                    Money::of($credit, $currency),
                );

                $cumulative[$account] += $debit - $credit;
            }

            $periods[] = new CurrencyStatement($currency, $lines);
            $snapshots[] = $cumulative;
        }

        $worlds[] = ['currency' => $currency, 'periods' => $periods, 'cumulative' => $snapshots];
    }

    return $worlds;
}

it('a nyitó plusz a mozgások egyenlő a zárővel, minden devizában, bitre', function () {
    foreach (range(1, 200) as $seed) {
        foreach (statement_world($seed) as $world) {
            foreach ($world['periods'] as $index => $statement) {
                foreach ($statement->lines as $line) {
                    $expected = $world['cumulative'][$index][$line->account];

                    expect($line->closing()->amountMinor)->toBe($expected)
                        ->and($line->closing()->amountMinor)->toBe($line->opening->amountMinor + $line->debits->amountMinor - $line->credits->amountMinor)
                        ->and($line->closing()->currency->code)->toBe($world['currency']->code);
                }
            }
        }
    }
});

it('az egyik időszak záró egyenlege a következő nyitója', function () {
    foreach (range(1, 200) as $seed) {
        foreach (statement_world($seed) as $world) {
            $periods = $world['periods'];

            for ($i = 1; $i < count($periods); $i++) {
                foreach ($periods[$i]->lines as $n => $line) {
                    expect($line->opening->amountMinor)->toBe($periods[$i - 1]->lines[$n]->closing()->amountMinor);
                }

                expect($periods[$i]->opening()->amountMinor)->toBe($periods[$i - 1]->closing()->amountMinor);
            }
        }
    }
});

it('a kimutatás összegei a sorok összegei, és a deviza kitevője szerint íródnak, tört nélkül', function () {
    foreach (range(1, 100) as $seed) {
        foreach (statement_world($seed) as $world) {
            foreach ($world['periods'] as $statement) {
                $sum = array_sum(array_map(fn (StatementLine $l): int => $l->closing()->amountMinor, $statement->lines));

                expect($statement->closing()->amountMinor)->toBe($sum)
                    ->and($statement->opening()->amountMinor + $statement->debits()->amountMinor - $statement->credits()->amountMinor)->toBe($statement->closing()->amountMinor);

                // The printed form parses back to the very same minor units: no float, no second rounding.
                foreach ($statement->lines as $line) {
                    $printed = explode(' ', $line->closing()->formatted())[0];
                    $parsed = (int) str_replace('.', '', $printed);

                    expect($parsed)->toBe($line->closing()->amountMinor)
                        ->and(str_contains($printed, '.'))->toBe($world['currency']->exponent > 0);
                }
            }
        }
    }
});

it('egy kimutatásban csak egy deviza lehet', function () {
    $eur = new Currency('EUR', 2);

    new CurrencyStatement($eur, [new StatementLine('1200', 'n', 'asset', Money::zero(new Currency('HUF', 0)), Money::zero($eur), Money::zero($eur))]);
})->throws(InvalidArgumentException::class);

it('a túlcsordulás kivétel, nem csendes körbefordulás', function () {
    $huf = new Currency('HUF', 0);

    (new StatementLine('1200', 'n', 'asset', Money::of(PHP_INT_MAX, $huf), Money::of(1, $huf), Money::zero($huf)))->closing();
})->throws(AmountOutOfRange::class);

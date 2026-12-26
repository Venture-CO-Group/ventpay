<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\CurrencyStatements;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * Aranyminta: a devizánkénti kimutatás (M7.11). A `currency-statement-01.json`
 * kézzel íródott a `trial-balance-01` eseményeiből, nem a kód kimenetéből, és
 * soha nem igazítjuk a kódhoz (tizennegyedik tiltás). Minden sor a saját
 * devizájának minor egységében: [nyitó, terhelés, jóváírás, záró].
 */
beforeEach(function () {
    Queue::fake();

    $this->tenant = Tenant::create(['slug' => 'golden-cs', 'name' => 'Golden CS', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('currency-statement-01.json');
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
});

it('minden hónap minden devizájának minden sora bitre egyezik az aranymintával', function (string $label) {
    [$year, $month] = array_map('intval', explode('-', $label));

    $bundle = app(CurrencyStatements::class)->forPeriod(new ReportPeriod($year, $month, 'UTC'));

    $actual = [];
    foreach ($bundle->statements as $statement) {
        foreach ($statement->lines as $line) {
            $actual[$statement->currency->code][$line->account] = [
                $line->opening->amountMinor, $line->debits->amountMinor, $line->credits->amountMinor, $line->closing()->amountMinor,
            ];
        }
    }

    // Order of currencies is the statement's (alphabetical); the golden file's is not meaning.
    $expected = $this->scenario['expected'][$label];
    ksort($expected);

    expect($actual)->toBe($expected)
        ->and($bundle->withheld)->toBeFalse();

    foreach ($bundle->statements as $statement) {
        // Every entry balances in its own currency, so a currency's lines sum to zero.
        expect($statement->opening()->amountMinor)->toBe(0)
            ->and($statement->closing()->amountMinor)->toBe(0)
            ->and($statement->balances())->toBeTrue();
    }
})->with(['2026-05', '2026-06', '2026-07']);

it('a hónapok egymásba érnek: az egyik záró a következő nyitó, az adatbázisból olvasva', function () {
    $reports = app(CurrencyStatements::class);
    $may = $reports->forPeriod(new ReportPeriod(2026, 5, 'UTC'));
    $june = $reports->forPeriod(new ReportPeriod(2026, 6, 'UTC'));

    foreach ($may->statements as $statement) {
        $next = $june->forCurrency($statement->currency->code);

        expect($next)->not->toBeNull();

        foreach ($statement->lines as $line) {
            $match = array_values(array_filter($next->lines, fn ($l): bool => $l->account === $line->account));

            expect($match)->toHaveCount(1)
                ->and($match[0]->opening->amountMinor)->toBe($line->closing()->amountMinor);
        }
    }
});

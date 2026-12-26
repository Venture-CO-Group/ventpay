<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * Aranyminta: a főkönyvi kivonat (M7.10). A `tests/Golden/accounting/` fájljai
 * kézzel íródtak, a 01/02/03/12-es főkönyvi aranymintákból — nem a kód
 * kimenetéből —, és soha nem igazítjuk őket a kódhoz (tizennegyedik tiltás).
 */
beforeEach(function () {
    Queue::fake();

    // UTC naptár, mert az aranyminta ablaka UTC hónap.
    $this->tenant = Tenant::create(['slug' => 'golden-tb', 'name' => 'Golden TB', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('trial-balance-01.json');
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
});

it('a májusi kivonat bitre egyezik az aranymintával, és a júniusi tétel kívül marad', function () {
    $bundle = app(AccountingReports::class)->bundle(new ReportPeriod(2026, 5, 'UTC'));

    $actual = [];
    foreach ($bundle->trialBalance->rows as $row) {
        $actual[$row->account] = ['debit' => $row->debit->amountMinor, 'credit' => $row->credit->amountMinor];
    }

    expect($actual)->toBe($this->scenario['expected_trial_balance'])
        ->and($bundle->trialBalance->totalDebit->amountMinor)->toBe($this->scenario['expected_totals']['debit'])
        ->and($bundle->trialBalance->totalCredit->amountMinor)->toBe($this->scenario['expected_totals']['credit'])
        ->and($bundle->trialBalance->balances())->toBeTrue()
        ->and($bundle->trialBalance->withheld)->toBeFalse();
});

it('a sorok a főkönyvi számlatükör szerinti névvel és típussal jönnek', function () {
    $bundle = app(AccountingReports::class)->bundle(new ReportPeriod(2026, 5, 'UTC'));
    $byAccount = [];
    foreach ($bundle->trialBalance->rows as $row) {
        $byAccount[$row->account] = [$row->name, $row->type];
    }

    expect($byAccount['2100'])->toBe(['Fizetendő ÁFA', 'liability'])
        ->and($byAccount['4100'])->toBe(['Előfizetési bevétel', 'revenue'])
        ->and(array_map('strval', array_keys($byAccount)))->toBe(['1100', '1200', '2100', '4100', '5100']);
});

it('a júniusi ablak csak a júniusi tételt tartalmazza', function () {
    $bundle = app(AccountingReports::class)->bundle(new ReportPeriod(2026, 6, 'UTC'));

    $june = [];
    foreach ($bundle->trialBalance->rows as $row) {
        $june[$row->account] = [$row->debit->amountMinor, $row->credit->amountMinor];
    }

    // 6 350 receivable; 5 000 revenue and 1 350 output VAT.
    expect($june)->toBe(['1200' => [6_350, 0], '2100' => [0, 1_350], '4100' => [0, 5_000]]);
});

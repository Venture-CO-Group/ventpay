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
 * Aranyminta (M7.10): a realizált árfolyamnyereség (4800) a főkönyvi kivonatban
 * ott van, de az ÁFA-alapban NEM — az alap kizárólag az értékesítési bevétel
 * (4100), amit a billing_document.finalized/credited könyvel. A fájl kézzel
 * íródott, és soha nem igazítjuk a kódhoz (tizennegyedik tiltás).
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant = Tenant::create(['slug' => 'golden-fx', 'name' => 'Golden FX', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('trial-balance-02-fx-difference.json');
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
    $this->bundle = app(AccountingReports::class)->bundle(new ReportPeriod(2026, 8, 'UTC'));
});

it('a kivonat bitre egyezik az aranymintával, a 4800 is benne van', function () {
    $actual = [];
    foreach ($this->bundle->trialBalance->rows as $row) {
        $actual[$row->account] = ['debit' => $row->debit->amountMinor, 'credit' => $row->credit->amountMinor];
    }

    expect($actual)->toBe($this->scenario['expected_trial_balance'])
        ->and($this->bundle->trialBalance->totalDebit->amountMinor)->toBe($this->scenario['expected_totals']['debit'])
        ->and($this->bundle->trialBalance->balances())->toBeTrue();
});

it('az ÁFA-alap csak az értékesítési bevétel: az árfolyamnyereség nem kerül bele, és a főkönyvi alap is ez', function () {
    $vat = $this->bundle->vat;

    expect($vat->totalNet())->toBe($this->scenario['expected_vat_base']['net'])
        ->and($vat->totalVat())->toBe($this->scenario['expected_vat_base']['vat'])
        ->and($vat->ledgerNet->amountMinor)->toBe($this->scenario['expected_vat_base']['net'])
        ->and($vat->agreesWithLedger())->toBeTrue();
});

it('a nem ÁFA-alapú bevétel külön soron, számlánként jelenik meg', function () {
    $lines = [];
    foreach ($this->bundle->otherRevenue as $line) {
        $lines[$line->account] = $line->amount->amountMinor;
        // 4800 is other income, not an advance-taxed amount.
        expect($line->kind)->toBe('other');
    }

    expect($lines)->toBe($this->scenario['expected_non_vat_revenue']);
});

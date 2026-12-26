<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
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
 * (A trial-balance-03 fixture helyett, amely a leírás+megtérülés esetén kétszeres
 * alapot rögzített; lásd az új fixture `source` mezőjét.)
 *
 * Aranyminta (M7.10): az ÁFA-alap BEJEGYZÉSENKÉNT, a forrásesemény szerint
 * áll elő — nem számlakód szerint. Token-csomag eladása (2300 a nettó), a
 * tokenfogyasztás (4200) nem alap, a megtérülés csak ÁFA-visszaállítással az.
 * A fájl kézzel íródott, soha nem igazítjuk a kódhoz (tizennegyedik tiltás).
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant = Tenant::create(['slug' => 'golden-base', 'name' => 'Golden base', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->scenario = $this->accountingFixture('trial-balance-04-vat-base-symmetric.json');
    $this->postAccountingFixture($this->scenario, $this->tenant->id);
    $this->period = new ReportPeriod(2026, 5, 'UTC');
    $this->bundle = app(AccountingReports::class)->bundle($this->period);
});

it('a kivonat bitre egyezik az aranymintával', function () {
    $actual = [];
    foreach ($this->bundle->trialBalance->rows as $row) {
        $actual[$row->account] = ['debit' => $row->debit->amountMinor, 'credit' => $row->credit->amountMinor];
    }

    expect($actual)->toBe($this->scenario['expected_trial_balance'])
        ->and($this->bundle->trialBalance->totalDebit->amountMinor)->toBe($this->scenario['expected_totals']['debit'])
        ->and($this->bundle->trialBalance->balances())->toBeTrue();
});

it('az ÁFA és az alap számlánként a forrásesemény szerint áll elő', function () {
    $postings = app(DocumentPostings::class);

    $byName = function (array $postings): array {
        $out = [];
        foreach ($postings as $p) {
            $name = array_search($p->documentId, $this->scenario['documents'], true);
            $out[$name === false ? '-' : $name] = $p->hufMinor;
        }
        ksort($out);

        return $out;
    };

    $vat = $byName($postings->outputVat($this->period->from, $this->period->to));
    $base = $byName($postings->vatBase($this->period->from, $this->period->to));

    $expectedVat = $this->scenario['expected_vat_by_document'];
    $expectedBase = $this->scenario['expected_base_by_document'];
    ksort($expectedVat);
    ksort($expectedBase);

    expect($vat)->toBe($expectedVat)->and($base)->toBe($expectedBase);
});

it('az ÁFA-bontás és a főkönyvi összeg megegyezik, az alap a golden szerinti', function () {
    $vat = $this->bundle->vat;

    expect($vat->totalVat())->toBe($this->scenario['expected_vat_base']['vat'])
        ->and($vat->totalNet())->toBe($this->scenario['expected_vat_base']['base'])
        ->and($vat->ledgerNet->amountMinor)->toBe($this->scenario['expected_vat_base']['base'])
        ->and($vat->ledgerVat->amountMinor)->toBe($this->scenario['expected_vat_base']['vat'])
        ->and($vat->agreesWithLedger())->toBeTrue();
});

it('a nem alap bevétel külön sor: a tokenfogyasztás előlegként már adózott, a többi egyéb', function () {
    $lines = [];
    foreach ($this->bundle->otherRevenue as $line) {
        $lines[$line->account] = ['amount' => $line->amount->amountMinor, 'kind' => $line->kind];
    }

    expect($lines)->toBe($this->scenario['expected_non_vat_revenue']);
});

it('a leírt, majd megtérült számla egy alapot és egy ÁFÁ-t ad, a részleges visszaírás pedig jelölt', function () {
    $vat = $this->bundle->vat;
    $names = array_flip($this->scenario['documents']);

    expect(array_map(fn (string $id): string => $names[$id], $vat->undeterminable))->toBe($this->scenario['expected_undeterminable']);
});

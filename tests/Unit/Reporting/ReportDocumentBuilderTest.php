<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Query\DocumentPosting;
use App\Modules\Ledger\Domain\Reconciliation\MonthReconciliation;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationRunRow;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Application\ReportDocumentBuilder;
use App\Modules\Reporting\Domain\Accounting\AccountingReportBundle;
use App\Modules\Reporting\Domain\Accounting\FiscalDocumentRow;
use App\Modules\Reporting\Domain\Accounting\NonVatRevenueLine;
use App\Modules\Reporting\Domain\Accounting\PspReconciliationReport;
use App\Modules\Reporting\Domain\Accounting\ReportMeta;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Accounting\TrialBalance;
use App\Modules\Reporting\Domain\Accounting\TrialBalanceRow;
use App\Modules\Reporting\Domain\Accounting\VatAnalytics;
use Illuminate\Support\Carbon;

function builder_under_test(): ReportDocumentBuilder
{
    return new ReportDocumentBuilder(new class implements Currencies
    {
        public function get(string $code): Currency
        {
            return new Currency($code, $code === 'HUF' ? 0 : 2);
        }

        public function all(): array
        {
            return [];
        }
    });
}

function builder_bundle(bool $provisional, bool $livemode = true, bool $closed = false): AccountingReportBundle
{
    $huf = new Currency('HUF', 0);
    $eur = new Currency('EUR', 2);

    return new AccountingReportBundle(
        new ReportMeta(new ReportPeriod(2026, 5, 'UTC'), $livemode, $provisional, $closed, Carbon::parse('2026-06-02T08:00:00Z')),
        new TrialBalance(
            [new TrialBalanceRow('2100', 'Fizetendő ÁFA', 'liability', Money::of(2_700, $huf), Money::of(13_163, $huf))],
            Money::of(2_700, $huf),
            Money::of(13_163, $huf),
            false,
        ),
        VatAnalytics::build([], [], [], Money::of(0, $huf), Money::of(0, $huf), $huf),
        [new FiscalDocumentRow('VP-2026-000001', 'invoice', Carbon::parse('2026-05-03T10:00:00Z'), 'doc-1', true, Money::of(12_700, $eur), Money::of(2_700, $eur))],
        new PspReconciliationReport(
            Money::of(320, $huf),
            Money::of(0, $huf),
            new MonthReconciliation(2026, 5, false, true, Carbon::parse('2026-06-01T00:00:00Z'), 0, [
                new ReconciliationRunRow('stripe', Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z'), 'HUF', 'completed', 5_000, 4_900, 4_900, 0),
            ]),
        ),
    );
}

it('ideiglenes főkönyvnél a jelzés a fejléc ELSŐ sora, és a dokumentumon is rajta van', function () {
    $document = builder_under_test()->build(builder_bundle(provisional: true), 'hu');

    expect($document->headerLines[0])->toBe('IDEIGLENES / PROVISIONAL')
        ->and($document->watermark)->toBe('IDEIGLENES / PROVISIONAL');
});

it('hiteles főkönyvnél nincs jelzés', function () {
    $document = builder_under_test()->build(builder_bundle(provisional: false), 'hu');

    expect($document->watermark)->toBeNull()
        ->and(implode("\n", $document->headerLines))->not->toContain('IDEIGLENES');
});

it('a világ és a zárás állapota ki van mondva', function () {
    $live = builder_under_test()->build(builder_bundle(false, livemode: true, closed: true), 'en');
    $test = builder_under_test()->build(builder_bundle(false, livemode: false, closed: false), 'en');

    expect(implode("\n", $live->headerLines))->toContain('LIVE')->and(implode("\n", $live->headerLines))->toContain('closed')
        ->and(implode("\n", $test->headerLines))->toContain('TEST')->and(implode("\n", $test->headerLines))->toContain('open');
});

it('a HUF összeg egész szám a cellában, a devizás összeg tizedes szöveg — float sehol', function () {
    $document = builder_under_test()->build(builder_bundle(false), 'hu');

    $trial = $document->sections[0];
    $fiscal = array_values(array_filter($document->sections, fn ($s): bool => str_contains($s->title, 'bizonylat') || str_contains($s->title, 'Fiskális')))[0];

    expect($trial->rows[0][3]->number)->toBe(2_700)
        ->and($fiscal->rows[0][0]->text)->toBe('VP-2026-000001')
        // 127.00 EUR as text, never a float cell.
        ->and(array_map(fn ($c) => $c->text, $fiscal->rows[0]))->toContain('127.00')
        ->and(array_map(fn ($c) => $c->number, $fiscal->rows[0]))->each->toBeNull();
});

it('a payout hiánya ki van mondva, nem nulla', function () {
    $document = builder_under_test()->build(builder_bundle(false), 'en');
    $text = json_encode($document->sections, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($text)->toContain('not available');
});

it('a szakaszok kötött sorrendben és a kért nyelven jönnek', function () {
    $hu = builder_under_test()->build(builder_bundle(false), 'hu');
    $en = builder_under_test()->build(builder_bundle(false), 'en');

    expect(count($hu->sections))->toBe(count($en->sections))
        ->and($hu->sections[0]->title)->not->toBe($en->sections[0]->title)
        ->and($en->sections[0]->title)->toBe('Trial balance');
});

it('az egyeztetési futás devizás összege tizedes szöveg, nem nyers minor egység', function () {
    $huf = new Currency('HUF', 0);
    $eur = new Currency('EUR', 2);

    $bundle = new AccountingReportBundle(
        new ReportMeta(new ReportPeriod(2026, 5, 'UTC'), true, false, false, Carbon::parse('2026-06-02T08:00:00Z')),
        new TrialBalance([], Money::of(0, $huf), Money::of(0, $huf), false),
        VatAnalytics::build([], [], [], Money::of(0, $huf), Money::of(0, $huf), $huf),
        [],
        new PspReconciliationReport(
            Money::of(0, $huf),
            Money::of(0, $huf),
            new MonthReconciliation(2026, 5, false, true, Carbon::parse('2026-06-01T00:00:00Z'), 0, [
                new ReconciliationRunRow('stripe', Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-06-01T00:00:00Z'), 'EUR', 'completed', 1_250, 1_200, 1_200, 0),
            ]),
        ),
        [],
    );

    $document = builder_under_test()->build($bundle, 'en');
    $psp = array_values(array_filter($document->sections, fn ($s): bool => str_contains($s->title, 'rovider') || str_contains($s->title, 'PSP')))[0];
    $run = array_values(array_filter($psp->rows, fn (array $row): bool => $row[0]->text === 'stripe'))[0];

    expect(array_map(fn ($c) => $c->text, $run))->toContain('12.50')->toContain('12.00')
        ->and(array_map(fn ($c) => $c->text, $run))->not->toContain('1250')
        ->and(array_map(fn ($c) => $c->number, $run))->each->toBeNull();
});

it('a nem ÁFA-alapú bevétel saját szakasz, nem az ÁFA-tábla Nettó oszlopában, a 4200 saját címkével', function () {
    $huf = new Currency('HUF', 0);

    $bundle = new AccountingReportBundle(
        new ReportMeta(new ReportPeriod(2026, 5, 'UTC'), true, false, false, Carbon::parse('2026-06-02T08:00:00Z')),
        new TrialBalance([], Money::of(0, $huf), Money::of(0, $huf), false),
        VatAnalytics::build([], [], [], Money::of(0, $huf), Money::of(0, $huf), $huf),
        [],
        new PspReconciliationReport(Money::of(0, $huf), Money::of(0, $huf), new MonthReconciliation(2026, 5, false, true, Carbon::parse('2026-06-01T00:00:00Z'), 0, [])),
        [
            new NonVatRevenueLine('4200', 'Token bevétel', Money::of(1_000, $huf), NonVatRevenueLine::ADVANCE_TAXED),
            new NonVatRevenueLine('4900', 'Egyéb bevétel', Money::of(5_000, $huf), NonVatRevenueLine::OTHER),
        ],
    );

    $document = builder_under_test()->build($bundle, 'en');
    $vat = $document->sections[1];
    $other = array_values(array_filter($document->sections, fn ($s): bool => str_contains(strtolower($s->title), 'not a vat base')))[0] ?? null;

    $vatText = implode(' ', array_map(fn (array $row) => implode(' ', array_map(fn ($c) => $c->text, $row)), $vat->rows));

    expect($other)->not->toBeNull()
        ->and($vatText)->not->toContain('4200')->not->toContain('4900')
        ->and(count($document->sections))->toBe(5);

    $text = implode("\n", array_map(fn (array $row) => implode('|', array_map(fn ($c) => $c->text, $row)), $other->rows));

    expect($text)->toContain('4200')->toContain('already taxed')
        ->and($text)->toContain('4900')->toContain('1000')->toContain('5000');
});

it('a nem meghatározható alapú bizonylat hangosan jelölt az ÁFA-szakaszban, az ÁFA marad', function () {
    $huf = new Currency('HUF', 0);
    $id = '00000000-0000-4000-8000-0000000000e1';

    $vat = VatAnalytics::build([new DocumentPosting($id, 1_700)], [new DocumentPosting($id, 10_000)], [], Money::of(1_700, $huf), Money::of(10_000, $huf), $huf, [$id]);

    $bundle = new AccountingReportBundle(
        new ReportMeta(new ReportPeriod(2026, 5, 'UTC'), true, false, false, Carbon::parse('2026-06-02T08:00:00Z')),
        new TrialBalance([], Money::of(0, $huf), Money::of(0, $huf), false),
        $vat,
        [],
        new PspReconciliationReport(Money::of(0, $huf), Money::of(0, $huf), new MonthReconciliation(2026, 5, false, true, Carbon::parse('2026-06-01T00:00:00Z'), 0, [])),
    );

    $document = builder_under_test()->build($bundle, 'en');
    $text = implode("\n", array_map(fn (array $row) => implode('|', array_map(fn ($c) => $c->text, $row)), $document->sections[1]->rows));

    expect($text)->toContain('BASE NOT DETERMINABLE')->toContain($id)->toContain('1700');
});

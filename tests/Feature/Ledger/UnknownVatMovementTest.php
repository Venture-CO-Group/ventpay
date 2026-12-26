<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\DocumentPostings;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Accounting\ReportPeriod;
use App\Modules\Reporting\Domain\Contracts\AccountingReports;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\PostsAccountingFixtures;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, PostsAccountingFixtures::class);

/**
 * M7.10: a 2100 movement that no known VAT rule (and no reversal rule) booked —
 * a manual posting, a reversal, an entry whose description matches nothing — is
 * never silently counted as VAT without a base: its document is flagged.
 */
beforeEach(function () {
    Queue::fake();
    $this->tenant = Tenant::create(['slug' => 'unknown-vat', 'name' => 'Unknown VAT', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->postAccountingFixture($this->accountingFixture('trial-balance-01.json'), $this->tenant->id);
    $this->from = Carbon::parse('2026-05-01T00:00:00Z');
    $this->to = Carbon::parse('2026-06-01T00:00:00Z');
});

it('ismert szabályokból álló időszakban nincs jelölt bizonylat', function () {
    expect(app(DocumentPostings::class)->vatBaseUndeterminable($this->from, $this->to))->toBe([]);
});

it('kézi könyvelés az ÁFA-számlán jelölt, nem csendben ÁFA alap nélkül', function () {
    Carbon::setTestNow('2026-05-20T10:00:00Z');
    $huf = new Currency('HUF', 0);
    $money = Money::of(500, $huf);

    app(Ledger::class)->post(new JournalEntryDraft(
        description: 'Manual VAT correction',
        currency: $huf,
        lines: [JournalLineDraft::debit('1200', $money, $money), JournalLineDraft::credit('2100', $money, $money)],
    ));

    $flagged = app(DocumentPostings::class)->vatBaseUndeterminable($this->from, $this->to);
    $bundle = app(AccountingReports::class)->bundle(new ReportPeriod(2026, 5, 'UTC'));

    expect($flagged)->toBe([DocumentPostings::NO_DOCUMENT])
        ->and($bundle->vat->undeterminable)->toBe([DocumentPostings::NO_DOCUMENT])
        // The VAT stays in the figures (and agrees with the ledger), flagged.
        ->and($bundle->vat->vatDifference())->toBe(0);

    Carbon::setTestNow();
});

it('a visszafordító (reverse) bejegyzés ÁFA-mozgása is jelölt', function () {
    Carbon::setTestNow('2026-05-21T10:00:00Z');

    $entry = (string) DB::table('journal_entries')->where('description', 'Billing document finalised')->orderBy('sequence')->value('id');
    app(Ledger::class)->reverse($entry, 'Storno of a finalised document');

    expect(app(DocumentPostings::class)->vatBaseUndeterminable($this->from, $this->to))->not->toBe([]);

    Carbon::setTestNow();
});

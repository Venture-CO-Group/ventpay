<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A dashboard sparkline-ja: a bevétel-számlák nettó forgalma naponta.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
});

afterEach(fn () => Carbon::setTestNow());

function revenue_entry(string $on, int $minor, string $debit = '1100', string $credit = '4100'): void
{
    Carbon::setTestNow(Carbon::parse($on));
    $money = Money::of($minor, new Currency('HUF', 0));

    app(Ledger::class)->post(new JournalEntryDraft(
        description: 'bevetel',
        currency: new Currency('HUF', 0),
        lines: [JournalLineDraft::debit($debit, $money, $money), JournalLineDraft::credit($credit, $money, $money)],
    ));
}

it('a bevétel NAPONTA összegződik, csak a bevétel-típusú számlákon', function () {
    revenue_entry('2026-05-01T10:00:00Z', 1_000);
    revenue_entry('2026-05-01T18:00:00Z', 500);
    revenue_entry('2026-05-03T09:00:00Z', 2_000);
    // Nem bevétel: követelés-oldali mozgás másik számlákon.
    revenue_entry('2026-05-02T09:00:00Z', 9_999, debit: '1100', credit: '2100');

    $days = app(Journal::class)->revenueByDay(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-05-04T00:00:00Z'));

    expect($days)->toBe(['2026-05-01' => 1_500, '2026-05-03' => 2_000]);
});

it('a bevétel ELLENTÉTELEZÉSE (terhelés a bevétel-számlán) csökkenti a napot', function () {
    revenue_entry('2026-05-01T10:00:00Z', 1_000);
    revenue_entry('2026-05-01T11:00:00Z', 300, debit: '4100', credit: '1100');

    $days = app(Journal::class)->revenueByDay(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-05-02T00:00:00Z'));

    expect($days)->toBe(['2026-05-01' => 700]);
});

it('az ablakon KÍVÜLI nap nem számít, és a másik bérlő sem', function () {
    revenue_entry('2026-04-30T23:59:00Z', 1_000);
    revenue_entry('2026-05-01T10:00:00Z', 100);

    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    revenue_entry('2026-05-01T10:00:00Z', 7_777);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $days = app(Journal::class)->revenueByDay(Carbon::parse('2026-05-01T00:00:00Z'), Carbon::parse('2026-05-02T00:00:00Z'));

    expect($days)->toBe(['2026-05-01' => 100]);
});

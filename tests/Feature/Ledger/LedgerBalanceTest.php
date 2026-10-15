<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

function post_pair(string $debitAccount, string $creditAccount, int $minor): void
{
    $money = Money::of($minor, new Currency('HUF', 0));

    test()->ledger->post(new JournalEntryDraft(
        description: 'probe',
        currency: new Currency('HUF', 0),
        lines: [
            JournalLineDraft::debit($debitAccount, $money, $money),
            JournalLineDraft::credit($creditAccount, $money, $money),
        ],
    ));
}

it('a számlatükör a spec 14.2 szerint van feltöltve', function () {
    $accounts = DB::table('ledger_accounts')->orderBy('code')->pluck('name', 'code')->all();

    // 17 since 2026-10-15: 4800 Árfolyamnyereség, 4900 Egyéb bevétel, 5400
    // Árfolyamveszteség (ADR 0011).
    expect($accounts)->toHaveCount(17)
        ->and($accounts['1100'])->toBe('PSP követelés')
        ->and($accounts['2200'])->toBe('Halasztott bevétel')
        ->and($accounts['2300'])->toBe('Token-kötelezettség')
        ->and($accounts['4100'])->toBe('Előfizetési bevétel')
        ->and($accounts['5100'])->toBe('PSP díj');
});

it('a számlatükör nem tenant-scoped — mindenki ugyanazt használja', function () {
    /** @var list<string> $scoped */
    $scoped = config('ventpay.tenancy.scoped_tables');

    expect($scoped)->not->toContain('ledger_accounts');
});

it('az egyenleg a tételek összegzése', function () {
    post_pair('1200', '4100', 12_700);
    post_pair('1200', '4100', 5_000);
    post_pair('1100', '1200', 10_000);

    // 1200: tartozik 17 700, követel 10 000.
    expect($this->ledger->balance('1200')->amountMinor)->toBe(7_700)
        ->and($this->ledger->balance('4100')->amountMinor)->toBe(-17_700)
        ->and($this->ledger->balance('1100')->amountMinor)->toBe(10_000);
});

it('az egyenleg üres számlán nulla, nem hiba', function () {
    expect($this->ledger->balance('2300')->amountMinor)->toBe(0);
});

it('ismeretlen számlakódra hibát ad, nem nullát', function () {
    expect(fn () => $this->ledger->balance('9999'))->toThrow(InvalidArgumentException::class);
});

it('az egyenleg megegyezik a tételek összegzésével — ezer véletlen tétel', function () {
    // Property-based: az egyenleg-lekérdezés és a soronkénti összegzés
    // ugyanazt a számot adja, bármilyen tételsorozatra.
    mt_srand(20260911);

    $expected = [];

    for ($i = 0; $i < 1_000; $i++) {
        $minor = mt_rand(1, 5_000_000);
        [$debit, $credit] = mt_rand(0, 1) === 0 ? ['1200', '4100'] : ['1100', '1200'];

        post_pair($debit, $credit, $minor);

        $expected[$debit] = ($expected[$debit] ?? 0) + $minor;
        $expected[$credit] = ($expected[$credit] ?? 0) - $minor;
    }

    foreach ($expected as $account => $amount) {
        expect($this->ledger->balance((string) $account)->amountMinor)->toBe($amount);
    }
});

it('a mérleg minden tétel után egyensúlyban van', function () {
    post_pair('1200', '4100', 12_700);
    post_pair('1100', '1200', 12_700);

    /** @var object{debits: int|string, credits: int|string} $totals */
    $totals = DB::selectOne(
        'select coalesce(sum(debit_minor), 0) as debits, coalesce(sum(credit_minor), 0) as credits
         from journal_lines'
    );

    expect((int) $totals->debits)->toBe((int) $totals->credits);
});

it('az egyenleg tenantonként külön áll', function () {
    post_pair('1200', '4100', 12_700);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect($this->ledger->balance('1200')->amountMinor)->toBe(0);
});

it('a devizás tétel HUF ellenértéke külön összegezhető', function () {
    $eur = Money::of(12_700, new Currency('EUR', 2));
    $huf = Money::of(5_080_000, new Currency('HUF', 0));

    $this->ledger->post(new JournalEntryDraft(
        description: 'devizás',
        currency: new Currency('EUR', 2),
        lines: [
            JournalLineDraft::debit('1200', $eur, $huf),
            JournalLineDraft::credit('4100', $eur, $huf),
        ],
    ));

    // A devizás egyenleg a saját devizájában, a HUF ellenérték külön —
    // a magyar könyvelés az utóbbit olvassa.
    expect($this->ledger->balance('1200', 'EUR')->amountMinor)->toBe(12_700)
        ->and($this->ledger->balanceInHuf('1200')->amountMinor)->toBe(5_080_000);
});

it('provisional, amíg a számlatükör nincs jóváhagyva', function () {
    // A LEDGER_AUTHORITATIVE emberi kapu (HUMAN-QUEUE #1): addig a ledger ír,
    // de nem hivatalos forrás, és ezt a válasznak ki kell mondania.
    expect(config('ventpay.live.ledger_authoritative'))->toBeFalse()
        ->and($this->ledger->isAuthoritative())->toBeFalse();
});

it('a jelölés a kapcsolót követi, nem a kódot', function () {
    config()->set('ventpay.live.ledger_authoritative', true);

    expect($this->ledger->isAuthoritative())->toBeTrue();
});

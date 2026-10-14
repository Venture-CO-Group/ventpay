<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Domain\UnbalancedEntry;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

function huf_money(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('a bizonylat véglegesítésének tételét a spec szerint írja', function () {
    // Spec 14.3: nettó 100 EUR + 27% ÁFA.
    $entry = $this->ledger->post(new JournalEntryDraft(
        description: 'billing_document.finalized',
        currency: new Currency('EUR', 2),
        lines: [
            JournalLineDraft::debit('1200', Money::of(12_700, new Currency('EUR', 2)), huf_money(5_080_000)),
            JournalLineDraft::credit('4100', Money::of(10_000, new Currency('EUR', 2)), huf_money(4_000_000)),
            JournalLineDraft::credit('2100', Money::of(2_700, new Currency('EUR', 2)), huf_money(1_080_000)),
        ],
    ));

    expect($entry->id)->not->toBeEmpty();

    $lines = DB::table('journal_lines')
        ->where('journal_entry_id', $entry->id)
        ->orderBy('line_number')
        ->get();

    expect($lines)->toHaveCount(3)
        ->and((int) $lines[0]->debit_minor)->toBe(12_700)
        ->and((int) $lines[0]->credit_minor)->toBe(0)
        ->and($lines[0]->account_code)->toBe('1200')
        ->and((int) $lines[1]->credit_minor)->toBe(10_000)
        ->and((int) $lines[2]->credit_minor)->toBe(2_700);
});

it('a kiegyenlítetlen vázlatot a domain elutasítja, mielőtt a DB-hez ér', function () {
    // A DB-kényszer a végső zár, de a hívó jobb hibát kap, ha a domain fogja —
    // és a hibaüzenet megmondja, mennyivel nem stimmel.
    expect(fn () => $this->ledger->post(new JournalEntryDraft(
        description: 'rossz tétel',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(12_700), huf_money(12_700)),
            JournalLineDraft::credit('4100', huf_money(10_000), huf_money(10_000)),
        ],
    )))->toThrow(UnbalancedEntry::class);
});

it('eltérő devizájú sort nem fogad el a tételen', function () {
    expect(fn () => $this->ledger->post(new JournalEntryDraft(
        description: 'kevert',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', Money::of(100, new Currency('EUR', 2)), huf_money(100)),
        ],
    )))->toThrow(InvalidArgumentException::class);
});

it('ellentételezésnél az eredeti érintetlen, az egyenleg nulla', function () {
    $original = $this->ledger->post(new JournalEntryDraft(
        description: 'payment.succeeded',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1100', huf_money(12_380), huf_money(12_380)),
            JournalLineDraft::debit('5100', huf_money(320), huf_money(320)),
            JournalLineDraft::credit('1200', huf_money(12_700), huf_money(12_700)),
        ],
    ));

    $reversal = $this->ledger->reverse($original->id, 'payment.refunded');

    expect($reversal->reversesEntryId)->toBe($original->id);

    // Az eredeti sorai bitre ugyanazok.
    $originalLines = DB::table('journal_lines')->where('journal_entry_id', $original->id)->get();

    expect($originalLines)->toHaveCount(3)
        ->and((int) $originalLines->firstWhere('account_code', '1100')->debit_minor)->toBe(12_380);

    // A két tétel együtt nullát ad minden számlán.
    foreach (['1100', '5100', '1200'] as $account) {
        expect($this->ledger->balance($account)->amountMinor)->toBe(0);
    }
});

it('az ellentételezés a tartozik és követel oldalt cseréli, nem negatív összeget ír', function () {
    $original = $this->ledger->post(new JournalEntryDraft(
        description: 'eredeti',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    ));

    $reversal = $this->ledger->reverse($original->id, 'sztornó');

    $lines = DB::table('journal_lines')->where('journal_entry_id', $reversal->id)->get();

    foreach ($lines as $line) {
        expect((int) $line->debit_minor)->toBeGreaterThanOrEqual(0)
            ->and((int) $line->credit_minor)->toBeGreaterThanOrEqual(0);
    }

    expect((int) $lines->firstWhere('account_code', '1200')->credit_minor)->toBe(100)
        ->and((int) $lines->firstWhere('account_code', '4100')->debit_minor)->toBe(100);
});

it('ugyanazt a tételt nem lehet kétszer ellentételezni', function () {
    $original = $this->ledger->post(new JournalEntryDraft(
        description: 'eredeti',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    ));

    $this->ledger->reverse($original->id, 'első ellentételezés');

    expect(fn () => $this->ledger->reverse($original->id, 'második'))
        ->toThrow(RuntimeException::class);
});

it('a kézi tétel négy szem elv nélkül elutasítva', function () {
    // Spec 14.4: created_by ≠ approved_by.
    expect(fn () => $this->ledger->postManual(
        new JournalEntryDraft(
            description: 'kézi korrekció',
            currency: $this->huf,
            lines: [
                JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
                JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
            ],
        ),
        createdBy: 'sso-anna',
        approvedBy: 'sso-anna',
    ))->toThrow(InvalidArgumentException::class);
});

it('a kézi tétel névtelen szerzőt vagy jóváhagyót sem fogad el', function () {
    // Az üres sztring két különböző értéknek látszik a négy szem ellenőrzésben,
    // közben egyik sem ember.
    $draft = new JournalEntryDraft(
        description: 'kézi korrekció',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    );

    expect(fn () => $this->ledger->postManual($draft, createdBy: '', approvedBy: 'sso-bertold'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->ledger->postManual($draft, createdBy: 'sso-anna', approvedBy: ''))
        ->toThrow(InvalidArgumentException::class);
});

it('nem létező tételt nem lehet ellentételezni', function () {
    // Más tenant tétele is „nem létező": a lekérdezés RLS mögött fut, tehát a
    // válasz nem árulja el, hogy létezik-e máshol.
    expect(fn () => $this->ledger->reverse((string) Str::uuid(), 'sztornó'))
        ->toThrow(InvalidArgumentException::class);
});

it('a kézi tétel két különböző emberrel átmegy, és mindkettőt rögzíti', function () {
    $entry = $this->ledger->postManual(
        new JournalEntryDraft(
            description: 'kézi korrekció',
            currency: $this->huf,
            lines: [
                JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
                JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
            ],
        ),
        createdBy: 'sso-anna',
        approvedBy: 'sso-bertold',
    );

    /** @var object{created_by: string, approved_by: string, manual: bool} $row */
    $row = DB::table('journal_entries')->where('id', $entry->id)->first();

    expect($row->created_by)->toBe('sso-anna')
        ->and($row->approved_by)->toBe('sso-bertold')
        ->and($row->manual)->toBeTrue();
});

it('a gépi tétel nem kap jóváhagyót, és nem kézi', function () {
    $entry = $this->ledger->post(new JournalEntryDraft(
        description: 'gépi',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    ));

    /** @var object{approved_by: ?string, manual: bool} $row */
    $row = DB::table('journal_entries')->where('id', $entry->id)->first();

    expect($row->approved_by)->toBeNull()
        ->and($row->manual)->toBeFalse();
});

it('tenant kötés nélkül nem ír tételt', function () {
    $this->context->forget();

    expect(fn () => $this->ledger->post(new JournalEntryDraft(
        description: 'nincs tenant',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    )))->toThrow(TenantContextMissing::class);
});

it('a tétel írása auditsort hagy', function () {
    $this->ledger->post(new JournalEntryDraft(
        description: 'auditált',
        currency: $this->huf,
        lines: [
            JournalLineDraft::debit('1200', huf_money(100), huf_money(100)),
            JournalLineDraft::credit('4100', huf_money(100), huf_money(100)),
        ],
    ));

    expect(DB::table('audit_logs')->where('resource_type', 'journal_entry')->count())->toBe(1);
});

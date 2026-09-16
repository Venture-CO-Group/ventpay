<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Ledger\Domain\HufNormalisation;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * Minden nem forintos tétel forintosítva is rögzül (spec 14.2, `huf_amount_minor`).
 *
 * A veszély nem a konverzió, hanem a KEREKÍTÉS. Soronként konvertálva és
 * soronként kerekítve a forintos tartozik- és követel-oldal eltérhet egy
 * forinttal, miközben az eredeti devizában bitre egyezik — és akkor a mérleg
 * az egyik pénznemben stimmel, a másikban nem. Egy tételen belül EGY konverzió
 * van, és a kapott forintot a largest remainder módszer osztja szét.
 */
function ledger_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function ledger_eur(int $minor): Money
{
    return Money::of($minor, new Currency('EUR', 2));
}

function fx_at(string $rate): Fx
{
    return new class($rate) implements Fx
    {
        public function __construct(private string $rate) {}

        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            $converted = (int) bcdiv(
                bcmul((string) $amount->amountMinor, $this->rate, 8),
                (string) (10 ** $amount->currency->exponent),
                0
            );

            return new FxConversion(
                amount: Money::of($converted, $into),
                askedFor: $onDate,
                rates: [new AppliedRate('rate-1', $amount->currency->code, $this->rate, 1, $onDate)],
            );
        }
    };
}

it('a forintos tételt nem konvertálja', function () {
    $draft = new JournalEntryDraft('Teszt', new Currency('HUF', 0), [
        JournalLineDraft::debit('1200', ledger_huf(12_700), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_huf(12_700), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('390'), '2026-05-01');

    expect($normalised->entry->lines[0]->hufAmount->amountMinor)->toBe(12_700)
        ->and($normalised->entry->lines[1]->hufAmount->amountMinor)->toBe(12_700)
        // Konverzió nem történt, tehát hivatkozni sincs mire.
        ->and($normalised->rateIds)->toBe([]);
});

it('a devizás tétel EGYSZER konvertálódik, és a forint is kiegyenlített', function () {
    // 127,00 EUR * 390 = 49 530 Ft.
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', ledger_eur(12_700), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_eur(10_000), ledger_huf(0)),
        JournalLineDraft::credit('2100', ledger_eur(2_700), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('390'), '2026-05-01');

    $debits = 0;
    $credits = 0;

    foreach ($normalised->entry->lines as $line) {
        $line->isDebit
            ? $debits += $line->hufAmount->amountMinor
            : $credits += $line->hufAmount->amountMinor;
    }

    expect($debits)->toBe(49_530)
        ->and($credits)->toBe(49_530)
        ->and($normalised->rateIds)->toBe(['rate-1']);
});

it('a KEREKÍTÉS nem bontja meg a forintos egyensúlyt', function () {
    // Három egyenlő követel-sor egy olyan összegre, ami hárommal nem osztható:
    // soronként konvertálva a három rész összege eltérne az egésztől.
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', ledger_eur(1_000), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_eur(334), ledger_huf(0)),
        JournalLineDraft::credit('4200', ledger_eur(333), ledger_huf(0)),
        JournalLineDraft::credit('4300', ledger_eur(333), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('387.51'), '2026-05-01');

    $debits = 0;
    $credits = 0;

    foreach ($normalised->entry->lines as $line) {
        $line->isDebit
            ? $debits += $line->hufAmount->amountMinor
            : $credits += $line->hufAmount->amountMinor;
    }

    expect($credits)->toBe($debits)
        // És az egész az egyszeri konverzió eredménye, nem három kerekítésé.
        ->and($debits)->toBe(3_875);
});

it('a konverzió a tétel EGÉSZÉRE megy, nem az első sorra', function () {
    // Enélkül a „soronként konvertálunk" hiba észrevétlen marad: minden
    // korábbi tesztemben az első sor ÖSSZEGE megegyezett a tétel összegével,
    // tehát a rossz megoldás ugyanazt adta. Két tartozik-sor kell hozzá.
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', ledger_eur(10_000), ledger_huf(0)),
        JournalLineDraft::debit('5100', ledger_eur(2_700), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_eur(12_700), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('390'), '2026-05-01');

    $debits = 0;

    foreach ($normalised->entry->lines as $line) {
        if ($line->isDebit) {
            $debits += $line->hufAmount->amountMinor;
        }
    }

    // 127,00 EUR * 390 = 49 530 Ft. Az első sorra konvertálva 39 000 lenne.
    expect($debits)->toBe(49_530)
        ->and($normalised->entry->lines[2]->hufAmount->amountMinor)->toBe(49_530);
});

it('minden sor kap forintot — nulla forintos sor nincs', function () {
    // Egy 0 Ft-os sor azt állítaná, hogy a tétel forintban nem ér semmit.
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', ledger_eur(3), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_eur(1), ledger_huf(0)),
        JournalLineDraft::credit('4200', ledger_eur(1), ledger_huf(0)),
        JournalLineDraft::credit('4300', ledger_eur(1), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('390'), '2026-05-01');

    foreach ($normalised->entry->lines as $line) {
        expect($line->hufAmount->amountMinor)->toBeGreaterThan(0);
    }
});

it('az összegek és a számlák változatlanok — csak a forintoszlop íródik', function () {
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', ledger_eur(12_700), ledger_huf(0)),
        JournalLineDraft::credit('4100', ledger_eur(12_700), ledger_huf(0)),
    ]);

    $normalised = HufNormalisation::apply($draft, fx_at('390'), '2026-05-01');

    expect($normalised->entry->lines[0]->accountCode)->toBe('1200')
        ->and($normalised->entry->lines[0]->amount->amountMinor)->toBe(12_700)
        ->and($normalised->entry->lines[0]->isDebit)->toBeTrue()
        ->and($normalised->entry->currency->code)->toBe('EUR');
});

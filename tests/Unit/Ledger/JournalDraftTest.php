<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A vázlat az utolsó pont, ahol egy tétel még olcsón elutasítható: innen a
 * hívó pontos üzenetet kap, a DB-kényszer pedig már csak a megkerülőket fogja.
 */
function draft_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('a nulla összegű sor nem sor', function () {
    // Egy nulla összegű tétel semmit nem könyvel, viszont elrontja a
    // sorszámozást és a sorok számára épülő ellenőrzéseket.
    expect(fn () => JournalLineDraft::debit('1200', draft_huf(0), draft_huf(0)))
        ->toThrow(InvalidArgumentException::class);
});

it('a negatív összeget az irány helyett előjelként adná meg — elutasítva', function () {
    expect(fn () => JournalLineDraft::credit('1200', draft_huf(-100), draft_huf(-100)))
        ->toThrow(InvalidArgumentException::class);
});

it('a HUF ellenérték csak HUF lehet', function () {
    // Enélkül egy EUR összeg kerülne a forintoszlopba, és a magyar könyvelés
    // számai csendben 400-szoros hibával állnának.
    expect(fn () => JournalLineDraft::debit('1200', draft_huf(100), Money::of(100, new Currency('EUR', 2))))
        ->toThrow(InvalidArgumentException::class);
});

it('csak négyjegyű számlakódot fogad el', function (string $code) {
    expect(fn () => JournalLineDraft::debit($code, draft_huf(100), draft_huf(100)))
        ->toThrow(InvalidArgumentException::class);
})->with(['0100', '120', '12000', 'A100', '', '12 0']);

it('a tükrözött sor a másik oldalon áll, ugyanazzal az összeggel', function () {
    $line = JournalLineDraft::debit('1200', draft_huf(100), draft_huf(100));
    $mirrored = $line->mirrored();

    expect($mirrored->isDebit)->toBeFalse()
        ->and($mirrored->debitMinor())->toBe(0)
        ->and($mirrored->creditMinor())->toBe(100)
        ->and($mirrored->mirrored()->isDebit)->toBeTrue();
});

it('egy sorból nem lesz tétel', function () {
    // Kettőnél kevesebb sorral a kiegyenlítettség kérdése értelmetlen.
    expect(fn () => new JournalEntryDraft(
        description: 'fél tétel',
        currency: new Currency('HUF', 0),
        lines: [JournalLineDraft::debit('1200', draft_huf(100), draft_huf(100))],
    ))->toThrow(InvalidArgumentException::class);
});

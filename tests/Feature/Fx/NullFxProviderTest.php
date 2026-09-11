<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\UnknownFxCurrency;

beforeEach(function () {
    $this->fx = app(FxProvider::class);
});

it('fix árfolyamtáblát ad, hálózat nélkül', function () {
    // Fake nélkül: egy kimenő hívás a globális preventStrayRequests miatt
    // kivételt dobna, és megbuktatná ezt a tesztet.
    $quote = $this->fx->quote('EUR', '2026-09-11');

    expect($quote->currency)->toBe('EUR')
        ->and($quote->unit)->toBe(1)
        ->and($quote->rate)->toBe('400.00')
        ->and($quote->source)->toBe('null');
});

it('a quote_date determinisztikus — a kért napot adja vissza', function () {
    expect($this->fx->quote('EUR', '2026-09-11')->quoteDate)->toBe('2026-09-11')
        ->and($this->fx->quote('EUR', '2026-01-02')->quoteDate)->toBe('2026-01-02');
});

it('ugyanarra a napra ugyanazt az árfolyamot adja', function () {
    expect($this->fx->quote('USD', '2026-09-11'))->toEqual($this->fx->quote('USD', '2026-09-11'));
});

it('az árfolyam nem float — sztring, bcmath-ra', function () {
    // A 0.1 + 0.2 típusú hiba egy árfolyamon ugyanúgy pénzben látszik, mint
    // egy összegen.
    expect($this->fx->quote('EUR', '2026-09-11')->rate)->toBeString();
});

it('a HUF önmagára egy az egyben vált', function () {
    $quote = $this->fx->quote('HUF', '2026-09-11');

    expect($quote->rate)->toBe('1.00')->and($quote->unit)->toBe(1);
});

it('ismeretlen devizára nem talál ki árfolyamot', function () {
    // A spec 7.3: a rendszer nem becsül. Egy kitalált árfolyam rosszabb, mint
    // egy hiba.
    expect(fn () => $this->fx->quote('XYZ', '2026-09-11'))->toThrow(UnknownFxCurrency::class);
});

it('a Null jegyzés sosem elavult, és ezt ki is mondja', function () {
    expect($this->fx->quote('EUR', '2026-09-11')->stale)->toBeFalse();
});

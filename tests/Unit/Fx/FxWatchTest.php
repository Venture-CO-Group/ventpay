<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\FxWatch;

it('a napi mozgás előjeles, egy tizedesre kerekített százalék', function () {
    $up = new FxWatch('EUR', '2026-10-13', '389.95', 1, '383.05', 1);
    $down = new FxWatch('EUR', '2026-10-13', '380.00', 1, '383.05', 1);

    expect($up->movePercent())->toBe('+1.8')
        ->and($down->movePercent())->toBe('-0.8');
});

it('az egységre vetít: a 100-ra és az 1-re közölt jegyzés összehasonlítható', function () {
    $watch = new FxWatch('JPY', '2026-10-13', '260.00', 100, '2.50', 1);

    expect($watch->movePercent())->toBe('+4.0');
});

it('az előző jegyzés nélkül nincs mozgás, és a küszöb sem sérül', function () {
    $watch = new FxWatch('EUR', '2026-10-13', '389.95', 1);

    expect($watch->movePercent())->toBeNull()->and($watch->movesBeyondBasisPoints(100))->toBeFalse();
});

it('a küszöb szigorúan nagyobbra sérül, mindkét irányban, a kerekítetlen értéken', function () {
    $exactly = new FxWatch('EUR', 'x', '110.00', 1, '100.00', 1);
    $over = new FxWatch('EUR', 'x', '110.01', 1, '100.00', 1);
    $under = new FxWatch('EUR', 'x', '89.00', 1, '100.00', 1);

    expect($exactly->movesBeyondBasisPoints(1_000))->toBeFalse()
        ->and($over->movesBeyondBasisPoints(1_000))->toBeTrue()
        ->and($under->movesBeyondBasisPoints(1_000))->toBeTrue();
});

it('a nulla közeli mozgás nem „+-0.0”', function () {
    $watch = new FxWatch('EUR', 'x', '99.99', 1, '100.00', 1);

    expect($watch->movePercent())->toBe('0.0');
});

it('az elavultság a napok száma a küszöbhöz mérve', function () {
    $watch = new FxWatch('USD', '2026-10-11', '362.97', 1);

    expect($watch->ageDays('2026-10-14'))->toBe(3)
        ->and($watch->isStale('2026-10-14', 2))->toBeTrue()
        ->and($watch->isStale('2026-10-14', 3))->toBeFalse();
});

it('a küszöb bázispontban is szigorúan nagyobbra sérül, tizedes százalékon is', function () {
    $watch = new FxWatch('EUR', 'x', '101.50', 1, '100.00', 1);
    $over = new FxWatch('EUR', 'x', '101.51', 1, '100.00', 1);

    expect($watch->movesBeyondBasisPoints(150))->toBeFalse()
        ->and($over->movesBeyondBasisPoints(150))->toBeTrue()
        ->and($over->movesBeyondBasisPoints(151))->toBeFalse();
});

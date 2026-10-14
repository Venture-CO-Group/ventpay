<?php

declare(strict_types=1);

use App\Modules\Tax\Domain\TraderName;

/**
 * #75: a VIES által tárolt név és a számlázási név egyezése — írásmódra
 * engedékeny, a megmaradó szavakra szigorú.
 */
it('egyezik, ha csak az írásmód, az ékezet, az írásjel vagy a jogi forma más — vagy a számlázási név rövidíti a bejegyzettet', function (string $a, string $b) {
    expect(TraderName::matches($a, $b))->toBeTrue();
})->with([
    ['BEISPIEL GMBH', 'Beispiel GmbH.'],
    ['PÉLDA KERESKEDELMI KFT', 'Példa Kereskedelmi Kft.'],
    ['MÜLLER & SÖHNE KG', 'Muller und Sohne'],
    ['ACME LIMITED', 'Acme Ltd'],
    ['BEISPIEL HANDEL GMBH', 'Beispiel Handel'],
]);

it('nem egyezik, ha más szavak maradnak', function (string $a, string $b) {
    expect(TraderName::matches($a, $b))->toBeFalse();
})->with([
    ['GROSSHANDEL NORD GMBH', 'Kovács János'],
    ['BEISPIEL TECHNIK GMBH', 'Beispiel Handel GmbH'],
    ['ACME LTD', 'Acne Ltd'],
    // A security review esete: magánszemély egy cég érvényes számával.
    ['MÜLLER GMBH', 'Hans Müller'],
    // Egyszavas számlázási név csak a teljes bejegyzett névvel egyezik.
    ['MÜLLER BAU GMBH', 'Müller'],
]);

it('egyszavas cégnév egyszavas számlázási névvel egyezik', function () {
    expect(TraderName::matches('ACME LTD', 'Acme'))->toBeTrue();
});

it('csak jogi formából álló vagy üres név semmivel nem egyezik', function () {
    expect(TraderName::matches('GMBH', 'GmbH'))->toBeFalse()
        ->and(TraderName::matches('', 'Beispiel'))->toBeFalse();
});

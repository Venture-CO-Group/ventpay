<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\DunningDecision;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;

/**
 * Specifikáció 15.1: a hibakód-osztály dönti el, mi történik — nem egységesen
 * „próbáljuk újra négyszer”.
 *
 * A kulcskülönbség az, hogy mi VÁLTOZHAT a következő kísérletig. Egy fedezet
 * nélküli kártyán holnap lehet pénz; egy lopottként jelzett kártyán semmi nem
 * lesz másképp, és az ismételt próbálkozást a kibocsátó maga is csalásként
 * olvassa.
 */
it('a fedezethiány teljes ütemtervet kap', function () {
    expect(DunningDecision::forFailure(GatewayFailure::InsufficientFunds))
        ->toBe(DunningDecision::Retry);
});

it('a sima elutasítás is újrapróbálható', function () {
    expect(DunningDecision::forFailure(GatewayFailure::Declined))->toBe(DunningDecision::Retry);
});

it('a LOPOTT kártyát nem próbáljuk újra, és a fizetési mód megy', function () {
    expect(DunningDecision::forFailure(GatewayFailure::CardStolen))
        ->toBe(DunningDecision::StopAndDetach);
});

it('a CSALÁSRA jelzett tranzakció ugyanígy', function () {
    expect(DunningDecision::forFailure(GatewayFailure::Fraudulent))
        ->toBe(DunningDecision::StopAndDetach);
});

it('az ERŐS ÜGYFÉLHITELESÍTÉS nem néma újrapróbálás — az ügyfelet kérdezzük', function () {
    // A spec 12.3 tiltja a néma retryt: a bank a vevőt akarja jelen látni, és
    // egy háttérben futó kísérlet ugyanúgy elbukik, csak most már négyszer.
    expect(DunningDecision::forFailure(GatewayFailure::AuthenticationRequired))
        ->toBe(DunningDecision::AskCustomer);
});

it('a LEJÁRT kártyához is az ügyfél kell', function () {
    expect(DunningDecision::forFailure(GatewayFailure::CardUnusable))
        ->toBe(DunningDecision::AskCustomer);
});

it('a rosszul megadott kártyaadathoz is', function () {
    expect(DunningDecision::forFailure(GatewayFailure::CardDetailsWrong))
        ->toBe(DunningDecision::AskCustomer);
});

it('a SAJÁT hibás kérésünket nem küldjük el négyszer', function () {
    expect(DunningDecision::forFailure(GatewayFailure::RequestRejected))
        ->toBe(DunningDecision::StopFinal);
});

it('az ISMERETLEN hibát véglegesnek vesszük, nem optimistán', function () {
    // Egy nem ismert kód mögött bármi lehet, akár csalásjelzés is. A
    // „próbáljuk meg azért” a rosszabbik alapértelmezés.
    expect(DunningDecision::forFailure(GatewayFailure::Unknown))->toBe(DunningDecision::StopFinal);
});

it('minden hibakódra van döntés — új eset nem csúszhat át hallgatólagosan', function () {
    foreach (GatewayFailure::cases() as $failure) {
        expect(DunningDecision::forFailure($failure))->toBeInstanceOf(DunningDecision::class);
    }
});

it('csak a RETRY ütemez újabb kísérletet', function () {
    expect(DunningDecision::Retry->schedulesAnotherAttempt())->toBeTrue()
        ->and(DunningDecision::AskCustomer->schedulesAnotherAttempt())->toBeFalse()
        ->and(DunningDecision::StopAndDetach->schedulesAnotherAttempt())->toBeFalse()
        ->and(DunningDecision::StopFinal->schedulesAnotherAttempt())->toBeFalse();
});

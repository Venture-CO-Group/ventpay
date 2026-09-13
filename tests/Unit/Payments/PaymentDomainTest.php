<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\MandateRef;
use App\Modules\Payments\Domain\Payment\PaymentMethodRef;
use Illuminate\Support\Carbon;

/**
 * A domain predikátumai, amikből más kód dönt.
 *
 * Egyik sem számol pénzt, de mindegyik eldönti, elmegy-e. Egy `isLive()`, ami
 * visszavont mandátumra igazat mond, egy vitatható terhelés; egy `isUsable()`,
 * ami leválasztott kártyára igazat mond, a tiltott újrapróbálás.
 */
it('a visszavont mandátum nem él', function () {
    $live = new MandateRef('m1', 'pm1', Carbon::parse('2026-01-01'), 'v1', 'HU');
    $revoked = new MandateRef(
        'm2', 'pm1', Carbon::parse('2026-01-01'), 'v1', 'HU', null, Carbon::parse('2026-02-01')
    );

    expect($live->isLive())->toBeTrue()
        ->and($revoked->isLive())->toBeFalse();
});

it('a leválasztott fizetési mód nem használható', function () {
    $usable = new PaymentMethodRef('pm1', 'c1', 'tok', 'visa', '4242');
    $detached = new PaymentMethodRef('pm2', 'c1', 'tok', 'visa', '4242', Carbon::parse('2026-02-01'));

    expect($usable->isUsable())->toBeTrue()
        ->and($detached->isUsable())->toBeFalse();
});

it('a vita minden állapotának van kimondott folytatása', function () {
    // A lezárt állapotokból nincs tovább — egy újranyíló vita ÚJ vita, saját
    // hivatkozással és saját bizonyítékkal.
    expect(DisputeState::WarningNeedsResponse->next())
        ->toBe([DisputeState::NeedsResponse, DisputeState::Won, DisputeState::Lost])
        ->and(DisputeState::NeedsResponse->next())
        ->toBe([DisputeState::UnderReview, DisputeState::Won, DisputeState::Lost])
        ->and(DisputeState::UnderReview->next())->toBe([DisputeState::Won, DisputeState::Lost])
        ->and(DisputeState::Won->next())->toBe([])
        ->and(DisputeState::Lost->next())->toBe([]);
});

it('a figyelmeztetés az egyetlen állapot, ahol a pénz még nálunk van', function () {
    // Ez dönti el, mennyi téríthető vissza: egy élő vita pénze már elment, és
    // rátéríteni annyi, mint ugyanazt az összeget kétszer visszaadni.
    $withheld = array_values(array_filter(
        DisputeState::cases(),
        fn (DisputeState $state): bool => $state->isWithheld(),
    ));

    expect($withheld)->toBe([DisputeState::NeedsResponse, DisputeState::UnderReview, DisputeState::Lost])
        ->and(DisputeState::WarningNeedsResponse->isWithheld())->toBeFalse()
        ->and(DisputeState::Won->isWithheld())->toBeFalse();
});

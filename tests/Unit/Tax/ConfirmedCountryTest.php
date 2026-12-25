<?php

declare(strict_types=1);

use App\Modules\Tax\Domain\ConfirmedCountry;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;

/**
 * M7.3 (ADR 0008 5.): a country confirmed for PRICING is the one the tax
 * decision would also accept as evidence (specifikáció 11.2) — at least two
 * pieces, none contradicting another. Anything less is `null`, and `null`
 * means "no override", never "the most likely country".
 */
function evidence_of(string ...$countries): array
{
    $kinds = [EvidenceKind::BillingAddress, EvidenceKind::PaymentMethodCountry, EvidenceKind::IpCountry, EvidenceKind::PhoneCountry];

    return array_map(
        fn (string $country, int $i): Evidence => new Evidence($kinds[$i], $country),
        $countries,
        array_keys($countries),
    );
}

it('két egyező bizonyítékból az ország megerősített', function () {
    expect(ConfirmedCountry::of(evidence_of('DE', 'DE')))->toBe('DE');
});

it('egyetlen bizonyíték — a számlázási cím egyedül — nem elég', function () {
    expect(ConfirmedCountry::of(evidence_of('DE')))->toBeNull();
});

it('nincs bizonyíték: null', function () {
    expect(ConfirmedCountry::of([]))->toBeNull();
});

it('ellentmondó bizonyítékból null, nem a legvalószínűbb ország', function () {
    // Két DE és egy HU: a többség NEM dönt (11.2: nem „a legvalószínűbbet”).
    expect(ConfirmedCountry::of(evidence_of('DE', 'DE', 'HU')))->toBeNull()
        ->and(ConfirmedCountry::of(evidence_of('DE', 'HU')))->toBeNull();
});

it('kisbetűs bevitel is ugyanaz az ország — a Evidence normalizál', function () {
    expect(ConfirmedCountry::of(evidence_of('de', 'DE')))->toBe('DE');
});

it('property: ahány egyező bizonyíték ≥ 2, az az ország; bármely eltérő bizonyíték null-t ad', function () {
    mt_srand(20261225);
    $countries = ['HU', 'DE', 'AT', 'FR', 'IT', 'ES', 'RO', 'SK', 'PL', 'NL'];

    for ($i = 0; $i < 500; $i++) {
        $count = mt_rand(0, 4);
        $picked = array_map(fn (): string => $countries[mt_rand(0, count($countries) - 1)], range(1, max($count, 1)));
        $picked = array_slice($picked, 0, $count);

        $distinct = count(array_unique($picked));
        $expected = ($count >= 2 && $distinct === 1) ? $picked[0] : null;

        expect(ConfirmedCountry::of(evidence_of(...$picked)))->toBe($expected);
    }
});

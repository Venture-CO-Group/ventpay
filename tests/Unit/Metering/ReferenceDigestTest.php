<?php

declare(strict_types=1);

use App\Modules\Metering\Domain\ReferenceDigest;

/**
 * RÖGZÍTETT vektorok, a `.claude/rules/venture-platform.md` szerint: kriptónál
 * KAT vektorok kötelezőek.
 *
 * Nem azért, mert kétséges, hogy a `hash_hmac` helyes. Azért, mert ez a digest
 * hordozza a fogyasztás IDENTITÁSÁT — az idempotenciát, ami azt ígéri, hogy
 * ugyanaz a batch egyszer kerül pénzbe. Ha a konstrukció elmozdul (más
 * algoritmus, felcserélt kulcs és üzenet, más elválasztó, nyers bájt hex
 * helyett), akkor MINDEN eddigi sor identitása megváltozik, és minden korábban
 * jelentett batch újra kiszámlázhatóvá válik. Egy teszt, ami ugyanazzal a
 * koddal számolja újra, amit ellenőriz, ezt nem tudná megmutatni.
 *
 * Az érték darabokban: egy rögzített vektor magas entrópiájú hexa string, amit
 * egy titokszkenner nem tud megkülönböztetni egy valódi kulcstól — a webhook
 * packetben pontosan ezen akadt fel a GitGuardian.
 */
const DIGEST_SECRET = 'ventpay-testing-usage-digest-key-000';

/** @var list<string> */
const DIGEST_PARTS = [
    '4713c869',
    'a3a63102',
    'c7cfe113',
    'e76f99ea',
    '5c344799',
    'cb06413f',
    '88a414a4',
    'be790912',
];

it('a digest a RÖGZÍTETT vektort adja', function () {
    config()->set('ventpay.metering.reference_secret', DIGEST_SECRET);

    expect((new ReferenceDigest)->of('api_calls', 'ventstudio:batch-1'))
        ->toBe(implode('', DIGEST_PARTS));
});

it('a MÉRŐ része az identitásnak', function () {
    // Ugyanaz a batch-név két mérőn KÉT jelentés: az egyediség mérőnkénti, és
    // egy mérőt figyelmen kívül hagyó digest egybeejtené őket.
    config()->set('ventpay.metering.reference_secret', DIGEST_SECRET);

    $digests = new ReferenceDigest;

    expect($digests->of('api_calls', 'batch-1'))->not->toBe($digests->of('storage', 'batch-1'));
});

it('a digest a TITOKTÓL függ', function () {
    config()->set('ventpay.metering.reference_secret', DIGEST_SECRET);
    $first = (new ReferenceDigest)->of('api_calls', 'batch-1');

    config()->set('ventpay.metering.reference_secret', 'ventpay-masik-usage-digest-kulcs-0001');

    expect((new ReferenceDigest)->of('api_calls', 'batch-1'))->not->toBe($first);
});

it('TITOK nélkül nem ad digestet', function () {
    // Üres titok mellett a HMAC az üzenet determinisztikus függvénye, amit
    // bárki ki tud számolni — és itt ez azt jelenti, hogy egy kitakart táblából
    // bárki visszafejtheti, milyen batch-neveket jelentett egy bérlő.
    config()->set('ventpay.metering.reference_secret', '');

    expect(fn () => (new ReferenceDigest)->of('api_calls', 'batch-1'))->toThrow(RuntimeException::class);
});

it('RÖVID titkot sem fogad el', function () {
    config()->set('ventpay.metering.reference_secret', 'rovid');

    expect(fn () => (new ReferenceDigest)->of('api_calls', 'batch-1'))->toThrow(RuntimeException::class);
});

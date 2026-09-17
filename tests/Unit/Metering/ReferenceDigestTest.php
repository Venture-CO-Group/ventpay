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
 * algoritmus, felcserélt kulcs és üzenet, más keretezés, nyers bájt hex
 * helyett), akkor MINDEN eddigi sor identitása megváltozik, és minden korábban
 * jelentett batch újra kiszámlázhatóvá válik. Egy teszt, ami ugyanazzal a
 * koddal számolja újra, amit ellenőriz, ezt nem tudná megmutatni.
 *
 * A vektorok FIXTURE-ben vannak, `tests/Golden/vectors/` alatt, mert pontosan
 * azok: aranyminták. A tizennegyedik tiltás rájuk is szól — „aranyminta-fixture
 * módosítása a kódhoz igazítva, külön review nélkül" —, és ez az a védelem,
 * amire egy KAT vektornak szüksége van. (A korábbi alak a hexát nyolc darabra
 * törve tartotta, hogy a titokszkenner ne lássa. Egy digest nem titok, hanem
 * kimenet; a darabolás viszont azt tanította volna a következő szerkesztőnek,
 * hogy a szkennert meg lehet kerülni.)
 */

/**
 * @return array{secret: string, key_id: string, vectors: list<array{note: string, tenant: string, meter: string, reference: string, digest: string}>}
 */
function digest_vectors(): array
{
    /** @var array{secret: string, key_id: string, vectors: list<array{note: string, tenant: string, meter: string, reference: string, digest: string}>} $decoded */
    $decoded = json_decode(
        (string) file_get_contents(__DIR__.'/../../Golden/vectors/reference-digest.json'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    return $decoded;
}

function with_test_key(): ReferenceDigest
{
    $vectors = digest_vectors();

    config()->set('ventpay.metering.reference_key_id', $vectors['key_id']);
    config()->set('ventpay.metering.reference_keys', [$vectors['key_id'] => $vectors['secret']]);

    return new ReferenceDigest;
}

it('a digest a RÖGZÍTETT vektorokat adja', function () {
    $digests = with_test_key();

    foreach (digest_vectors()['vectors'] as $vector) {
        expect($digests->of($vector['tenant'], $vector['meter'], $vector['reference']))
            ->toBe($vector['digest'], $vector['note']);
    }
});

it('a HATÁROK nem mozdulnak el: a keretezés egyértelmű', function () {
    // Ez a packet legdrágább hibája volt. Az üzenet `mérő . ":" . referencia`
    // volt, a mérőkulcs pedig tartalmazhat kettőspontot: a `ventstudio` mérő
    // `api:batch-1` referenciával és a `ventstudio:api` mérő `batch-1`
    // referenciával UGYANAZT az üzenetet adta. Mérve: a második batch
    // duplikátumként elnyelődött, száz egység sosem került számlára.
    //
    // Hossz-prefixszel `9:ventstudio11:api:batch-1` és
    // `14:ventstudio:api7:batch-1` — nincs az a bemenet, ami egybeesne.
    $digests = with_test_key();
    $tenant = digest_vectors()['vectors'][0]['tenant'];

    expect($digests->of($tenant, 'ventstudio', 'api:batch-1'))
        ->not->toBe($digests->of($tenant, 'ventstudio:api', 'batch-1'));

    // Ugyanez az üres résszel: `0:` nem tűnik el az üzenetből.
    expect($digests->of($tenant, '', 'a'))->not->toBe($digests->of($tenant, 'a', ''));

    // És a számjegyekkel kezdődő referenciával, ami maga is hossz-prefixnek
    // látszik.
    expect($digests->of($tenant, 'm', '1:x'))->not->toBe($digests->of($tenant, 'm', '1:x '));
});

it('a BÉRLŐ része az identitásnak', function () {
    // Két bérlő ugyanazzal a batch-névvel két jelentés. Egy digest, ami
    // bérlőhatáron át összehasonlítható, önmagában is szivárgás: elárulja,
    // hogy egy másik bérlő jelentett-e már ilyen nevű batch-et.
    $digests = with_test_key();

    expect($digests->of('11111111-1111-4111-8111-111111111111', 'api_calls', 'batch-1'))
        ->not->toBe($digests->of('22222222-2222-4222-8222-222222222222', 'api_calls', 'batch-1'));
});

it('a MÉRŐ része az identitásnak', function () {
    // Ugyanaz a batch-név két mérőn KÉT jelentés: az egyediség mérőnkénti, és
    // egy mérőt figyelmen kívül hagyó digest egybeejtené őket.
    $digests = with_test_key();
    $tenant = digest_vectors()['vectors'][0]['tenant'];

    expect($digests->of($tenant, 'api_calls', 'batch-1'))
        ->not->toBe($digests->of($tenant, 'storage', 'batch-1'));
});

it('a digest a TITOKTÓL függ', function () {
    $digests = with_test_key();
    $tenant = digest_vectors()['vectors'][0]['tenant'];
    $first = $digests->of($tenant, 'api_calls', 'batch-1');

    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-masik-usage-digest-kulcs-0001']);

    expect((new ReferenceDigest)->of($tenant, 'api_calls', 'batch-1'))->not->toBe($first);
});

it('MINDEN konfigurált kulcs alatt megadja a digestet', function () {
    // Ez a forgatás egésze. Egy kitakart referenciát nem lehet újra digestelni
    // — az üzenet már nincs meg —, tehát a régi sorokat nem lehet új kulcsra
    // átszámolni. A keresés ezért minden kulcsot megkérdez, és a sor
    // megmondja, melyik írta.
    config()->set('ventpay.metering.reference_key_id', 'v2');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'v2' => 'ventpay-testing-usage-digest-key-002',
    ]);

    $digests = new ReferenceDigest;
    $tenant = digest_vectors()['vectors'][0]['tenant'];

    $all = $digests->underEveryKey($tenant, 'api_calls', 'batch-1');

    expect($all)->toHaveKeys(['v1', 'v2'])
        ->and($all['v1'])->not->toBe($all['v2'])
        // Az aktuális kulcs az, amivel az ÚJ sor készül.
        ->and($digests->of($tenant, 'api_calls', 'batch-1'))->toBe($all['v2'])
        ->and($digests->currentKeyId())->toBe('v2');
});

it('a KIÜRÍTETT kulcsrés kiesik, és ez a forgatás visszafordíthatatlan fele', function () {
    // Egy kulcs nyugdíjazása pontosan azokat a referenciákat szabadítja fel,
    // amiket az a kulcs készített — szándékos aktus, nem mellékhatás. A teszt
    // azt rögzíti, hogy KIESIK, tehát a keresés többé nem találja meg őket.
    config()->set('ventpay.metering.reference_key_id', 'v2');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => '',
        'v2' => 'ventpay-testing-usage-digest-key-002',
    ]);

    expect(array_keys((new ReferenceDigest)->underEveryKey('t', 'api_calls', 'batch-1')))->toBe(['v2']);
});

it('ÜRES titkú kulccsal nem ad digestet', function () {
    // Üres titok mellett a HMAC az üzenet determinisztikus függvénye, amit
    // bárki ki tud számolni — és itt ez azt jelenti, hogy egy kitakart táblából
    // bárki visszafejtheti, milyen batch-neveket jelentett egy bérlő.
    //
    // Amit ez MÉR, az a kulcstár szűrése: az üres rés kiesik, tehát az
    // aktuális kulcsnak nincs titka, és a `currentKeyId()` áll meg. Az `under()`
    // saját üres-titok ága emiatt elérhetetlen — ott védelem marad egy jövőbeli
    // hívó ellen, de nem ez a teszt tartja.
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => '']);

    expect(fn () => (new ReferenceDigest)->of('t', 'api_calls', 'batch-1'))->toThrow(RuntimeException::class);
});

it('RÖVID titkot sem fogad el', function () {
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'rovid']);

    expect(fn () => (new ReferenceDigest)->of('t', 'api_calls', 'batch-1'))->toThrow(RuntimeException::class);
});

it('ISMERETLEN aktuális kulccsal nem ad digestet', function () {
    // Enélkül egy elgépelt kulcsazonosító csendben nulla kulcsot jelentene: a
    // keresés semmit sem találna, és MINDEN batch újra kiszámlázódna.
    config()->set('ventpay.metering.reference_key_id', 'v9');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);

    expect(fn () => (new ReferenceDigest)->currentKeyId())->toThrow(RuntimeException::class);
    expect(fn () => (new ReferenceDigest)->underEveryKey('t', 'api_calls', 'batch-1'))
        ->toThrow(RuntimeException::class);
});

it('a kulcsazonosító CÍMKE, nem szabad szöveg', function () {
    // Oszlopba és hibaüzenetbe kerül, és tizenhat karakter fér neki: egy
    // harminchárom karakteres, de KONFIGURÁLT azonosító minden `record()`-ot
    // elbuktatna egy „value too long" hibával.
    //
    // A rossz címke bekerül a kulcstárba is, különben az elutasítás oka nem a
    // minta lenne, hanem a hiányzó rés — és mérve pontosan ez volt a helyzet:
    // a mintát `/^.*$/`-ra cserélve mind a 152 teszt zöld maradt.
    foreach (['V1', 'kulcs azonosito', 'ez-egy-tul-hosszu-kulcsazonosito', '-v1', ''] as $keyId) {
        config()->set('ventpay.metering.reference_key_id', $keyId);
        config()->set('ventpay.metering.reference_keys', [$keyId => 'ventpay-testing-usage-digest-key-000']);

        expect(fn () => (new ReferenceDigest)->currentKeyId())
            ->toThrow(RuntimeException::class, 'not a label');
    }
});

it('SZÁMJEGY-nevű kulcsrést nem fogad el', function () {
    // A PHP a decimális tömbkulcsot visszaalakítja `int`-té, és egy `(string)`
    // cast az értékadásnál ezt NEM állítja meg. Mérve: egy `2026` nevű rés
    // átment a mintán, a telepítés-ellenőrző „ok"-ot írt, aztán minden jelentés
    // `TypeError`-ral halt meg a címke-ellenőrzésnél, strict types alatt. A
    // címke ezért BETŰVEL kezdődik — egy azonosító, ami nem lehet egész szám,
    // a legolcsóbb módja annak, hogy végig string maradjon.
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        '2026' => 'ventpay-testing-usage-digest-key-002',
    ]);

    expect(fn () => (new ReferenceDigest)->underEveryKey('t', 'api_calls', 'batch-1'))
        ->toThrow(RuntimeException::class, 'not a label');
});

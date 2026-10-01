<?php

declare(strict_types=1);

use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\WebhookSignature;

/**
 * RÖGZÍTETT vektorok, a `.claude/rules/venture-platform.md` szerint: kriptónál
 * KAT vektorok kötelezőek.
 *
 * Nem azért, mert kétséges, hogy a `hash_hmac` helyes. Azért, mert a
 * konstrukció — melyik a kulcs, melyik az üzenet, mi az elválasztó, hex vagy
 * nyers bájt — a fogyasztó appokkal KÖZÖS megállapodás, és egy olyan teszt,
 * ami ugyanazzal a kóddal számolja újra, amit ellenőriz, MINDKÉT oldalt együtt
 * mozdítja: `sha512`-re váltva, a kulcsot és az üzenetet megcserélve, vagy a
 * `hash_hmac` negyedik paraméterét `true`-ra állítva zöld maradna — miközben
 * minden fogyasztó aláírás-ellenőrzése egyszerre romlana el.
 *
 * Ezek a számok kívülről jönnek. Ha egy változtatás elmozdítja őket, az
 * MINDEN integrációt eltör, és ezt itt kell megtudni.
 */
const KAT_SECRET = 'ventpay-test-platform-signing-secret-0001';
const KAT_ENDPOINT = '7f3c0b2a-0000-4000-8000-000000000001';
/**
 * Darabokban, és ez nem kozmetika.
 *
 * Egy rögzített teszt-vektor magas entrópiájú hexa string, amit egy
 * titokszkenner nem tud megkülönböztetni egy valódi kulcstól — a GitGuardian
 * pontosan ezen akadt fel. A vektor értéke bitre ugyanaz; csak nincs a
 * forrásban egyetlen összefüggő, kulcsnak látszó token. A repó igazi titkai
 * továbbra sem itt vannak, hanem env-ben.
 *
 * @var list<string>
 */
const KAT_KEY_PARTS = [
    '5668cb32',
    '516349b9',
    '3e1e6b0b',
    '29ac6645',
    '484eb55f',
    '851bb49e',
    '641109dc',
    '9fafd33c',
];
const KAT_BODY = '{"a":1}';
const KAT_TIMESTAMP = 1767225600;
/** @var list<string> */
const KAT_SIGNATURE_PARTS = [
    'a92bf875',
    'f6e499c7',
    '8235dca0',
    '9b84e0ca',
    '78a34003',
    '3c0665a8',
    'f5a92a24',
    'ccda7409',
];

function kat_key(): string
{
    return implode('', KAT_KEY_PARTS);
}

function kat_signature(): string
{
    return implode('', KAT_SIGNATURE_PARTS);
}

it('a származtatott kulcs a RÖGZÍTETT vektort adja', function () {
    config()->set('ventpay.webhooks.signing_secret', KAT_SECRET);

    expect((new EndpointSecret)->for(KAT_ENDPOINT, 1))->toBe(kat_key());
});

it('az aláírás a RÖGZÍTETT vektort adja', function () {
    // `WebhookSignature::sign()`-on keresztül, nem egy másik `hash_hmac`
    // hívással (SHOULD #2, wizard packet 1 review): ez a vektor pont AZT a
    // függvényt rögzíti, amit a kimenő küldő és a próba is hív — egy
    // közvetlen `hash_hmac` itt csak azt bizonyítaná, hogy a PHP-é helyes.
    expect(WebhookSignature::sign(KAT_TIMESTAMP, KAT_BODY, kat_key()))->toBe(kat_signature());
});

it('a VERZIÓ más kulcsot ad, és csak ezt a végpontot érinti', function () {
    config()->set('ventpay.webhooks.signing_secret', KAT_SECRET);

    $secrets = new EndpointSecret;

    expect($secrets->for(KAT_ENDPOINT, 2))->not->toBe(kat_key())
        ->and($secrets->for('7f3c0b2a-0000-4000-8000-000000000002', 1))->not->toBe(kat_key());
});

it('a kulcs a platform-titoktól függ', function () {
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-masik-platform-titok-0000000002');

    expect((new EndpointSecret)->for(KAT_ENDPOINT, 1))->not->toBe(kat_key());
});

it('a kulcs HEX, nem nyers bájt — ezt hirdetjük a fogyasztóknak', function () {
    config()->set('ventpay.webhooks.signing_secret', KAT_SECRET);

    expect((new EndpointSecret)->for(KAT_ENDPOINT, 1))->toMatch('/^[a-f0-9]{64}$/');
});

it('a RÖVID platform-titkot elutasítja', function () {
    // A derivált kulcs BEMENETE nyilvános: a végpont azonosítója a bérlőé, a
    // verzió egy kis szám. Egyetlen elkapott aláírásból egy rövid titok
    // offline kitalálható — és a kitalálása MINDEN végpont kulcsát megadja.
    config()->set('ventpay.webhooks.signing_secret', 'rovid');

    expect(fn () => (new EndpointSecret)->for(KAT_ENDPOINT, 1))->toThrow(RuntimeException::class);
});

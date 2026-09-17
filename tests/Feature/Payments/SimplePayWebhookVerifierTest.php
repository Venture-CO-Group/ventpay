<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\WebhookNotVerified;
use App\Modules\Payments\Infrastructure\SimplePay\SimplePayWebhookVerifier;

/**
 * A második adapter aláírás-ellenőrzője, RÖGZÍTETT vektorokkal.
 *
 * A `.claude/rules/venture-platform.md` kriptóra KAT vektorokat követel, és itt
 * ennek konkrét tétje van: ez az ellenőrzés az EGYETLEN dolog, ami egy hamis
 * „kifizetve" értesítést megkülönböztet egy valóditól. Ha a konstrukció
 * elmozdul — más algoritmus, hex bájt helyett, felcserélt kulcs és üzenet,
 * újrakódolt törzs az eredeti helyett —, a végpont vagy mindent elfogad, vagy
 * semmit; és mindkettő csendben történik.
 *
 * A vektorokat egy FÜGGETLEN implementáció állította elő, nem a vizsgált
 * osztály, és a `tests/Golden/vectors/` alatt élnek, ahol a tizennegyedik
 * tiltás védi őket.
 */

/**
 * @return array{secret: string, vectors: list<array{note: string, body: string, signature: string}>}
 */
function simplepay_vectors(): array
{
    /** @var array{secret: string, vectors: list<array{note: string, body: string, signature: string}>} $decoded */
    $decoded = json_decode(
        (string) file_get_contents(__DIR__.'/../../Golden/vectors/simplepay-signature.json'),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    return $decoded;
}

beforeEach(function () {
    config()->set('ventpay.payments.simplepay.secret', simplepay_vectors()['secret']);

    $this->verifier = new SimplePayWebhookVerifier;
});

it('a RÖGZÍTETT vektorok ALÁÍRÁSA mind egyezik', function () {
    // A teszt korábbi alakja SEMMIT nem mért. A Pest `toContain`-je
    // VARIADIKUS tűlista, nem `(tű, üzenet)` pár — tehát a második argumentum
    // is tűként számított, és egy elutasított aláírás is átment rajta. Négy
    // vektorból egy volt valóban bizonyítva.
    //
    // Most az aláírás-ellenőrzés kimenete van állítva, vektoronként: az üres
    // és a szóközös törzs ALÁÍRÁSA jó, csak az esemény névtelen — az a MÁSIK
    // elutasítás, és ezt külön mondjuk ki.
    foreach (simplepay_vectors()['vectors'] as $vector) {
        $verification = $this->verifier->verify($vector['body'], ['Signature' => $vector['signature']]);

        expect($verification->reason ?? '')
            ->not->toContain('does not match the body');

        $names = str_contains($vector['body'], '"transactionId"');

        expect($verification->verified)->toBe($names, $vector['note']);
    }
});

it('a VALÓDI értesítést a tranzakció azonosítójával engedi tovább', function () {
    $vector = simplepay_vectors()['vectors'][0];

    expect($this->verifier->verify($vector['body'], ['Signature' => $vector['signature']])->eventIdOrFail())
        ->toBe('9912345');
});

it('a MEGRENDELÉS azonosítója nem elég névnek', function () {
    // A szolgáltató egy megrendelésről többször is értesít — engedélyezve, majd
    // kifizetve. Az `orderRef`-re kulcsolva a második értesítés a első
    // duplikátuma lenne, és eldobnánk: a pénz beérkezését.
    $vector = simplepay_vectors()['vectors'][0];

    expect($this->verifier->verify($vector['body'], ['Signature' => $vector['signature']])->eventIdOrFail())
        ->not->toBe('VP-2026-0001');
});

it('EGYETLEN bájt a törzsben más aláírás', function () {
    // A záró szóköz külön vektor, mert pont ez az a fajta eltérés, amit egy
    // újrakódolás eltüntetne — és akkor a saját szerializálónk kimenetét
    // ellenőriznénk, nem azt, amit a szolgáltató küldött.
    $vectors = simplepay_vectors()['vectors'];

    expect($vectors[0]['signature'])->not->toBe($vectors[3]['signature']);

    // És a helyes aláírás a MÁSIK törzshöz nem jó.
    expect($this->verifier->verify($vectors[3]['body'], ['Signature' => $vectors[0]['signature']])->verified)
        ->toBeFalse();
});

it('ALÁÍRÁS nélkül elutasít', function () {
    expect($this->verifier->verify('{"transactionId":"1"}', [])->verified)->toBeFalse();
});

it('TITOK nélkül elutasít, és megmondja, hogy ez a baj', function () {
    // Egy friss telepítés alapállapota. A csendes elfogadás lenne a három közül
    // a legrosszabb: egy végpont, ami mindent beenged, amíg valaki ki nem
    // tölti a titkot.
    config()->set('ventpay.payments.simplepay.secret', '');

    $verification = $this->verifier->verify('{"transactionId":"1"}', ['Signature' => 'akarmi']);

    expect($verification->verified)->toBeFalse()
        ->and($verification->reason)->toContain('No SimplePay secret is configured');
});

it('ROSSZ titokkal aláírt értesítést elutasít', function () {
    $vector = simplepay_vectors()['vectors'][0];

    $forged = base64_encode(hash_hmac('sha384', $vector['body'], 'ventpay-testing-masik-titok-000001', true));

    expect($this->verifier->verify($vector['body'], ['Signature' => $forged])->verified)->toBeFalse();
});

it('a fejléc nevét KIS-NAGYBETŰ nélkül fogadja', function () {
    // Egy proxy szabadon átírja a fejlécnevek betűméretét, és egyik sem
    // egyezik meg a másikkal.
    $vector = simplepay_vectors()['vectors'][0];

    foreach (['Signature', 'signature', 'SIGNATURE'] as $name) {
        expect($this->verifier->verify($vector['body'], [$name => $vector['signature']])->verified)->toBeTrue();
    }
});

it('a NEM ELLENŐRZÖTT eseményt nem lehet véletlenül elolvasni', function () {
    // Minden objektum igaz PHP-ban, tehát egy `if ($verification)` átengedne
    // egy elutasítottat. Az azonosítót kérve vagy kap egyet, vagy kivételt.
    expect(fn () => $this->verifier->verify('{}', [])->eventIdOrFail())
        ->toThrow(WebhookNotVerified::class);
});

it('TRANZAKCIÓ NÉLKÜLI, de helyesen aláírt értesítést sem enged tovább', function () {
    // Az aláírás azt mondja meg, KI küldte, nem azt, hogy MI az. Egy hiteles,
    // de névtelen értesítés nem esemény: nincs mire kulcsolni, tehát a
    // visszajátszás elleni egyetlen védelem sem működne rajta.
    foreach (['{}', '{"transactionId":""}', '{"transactionId":{"a":1}}', '"csak szoveg"', '5'] as $body) {
        $verification = $this->verifier->verify($body, [
            'Signature' => base64_encode(hash_hmac('sha384', $body, simplepay_vectors()['secret'], true)),
        ]);

        expect($verification->verified)->toBeFalse($body);
    }
});

it('OLVASHATATLAN JSON-t sem, akkor sem, ha az aláírás stimmel', function () {
    $body = '{ nem json';

    $verification = $this->verifier->verify($body, [
        'Signature' => base64_encode(hash_hmac('sha384', $body, simplepay_vectors()['secret'], true)),
    ]);

    expect($verification->verified)->toBeFalse()
        ->and($verification->reason)->toContain('not readable JSON');
});

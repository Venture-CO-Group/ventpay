<?php

declare(strict_types=1);

// The sha256 of each published version's source. Changing one of these is
// changing a contract customers accepted: publish a new version instead.
const PUBLISHED_ASZF_1_0 = '17828cf035e219a1bd3f5cf6721c52682a55eb1bb420c082a5c41c744f565cb9';
const PUBLISHED_ASZF_VEMOA_1_0 = '004021f77dfd35d878bce81b5cd1a8b977f29c1ed0843a9467450e4affafe55d';

// 1.1 (2026-11-01): Elavon as a choosable payment partner. Published, not
// current — making it current is the owner's act (HUMAN-QUEUE #144).
const PUBLISHED_ASZF_1_1 = '4a5ae3cd5ca8b329e6c56700241c2d6a43730d15e09e068dedb3a40349b177a5';
const PUBLISHED_ASZF_VEMOA_1_1 = 'f0307a41e21c1105de9f4978ff5818c526d36205bb0ceb9e50c3bf57dd75b9bd';

/**
 * A ventPay ÁSZF-je és a Vemoa-melléklet nyilvános oldalként (tulajdonosi
 * döntés, 2026-10-28, HUMAN-QUEUE #113): stabil cím a hatályos változatra,
 * verziózott állandó cím minden közzétett változatra. A bérlőnkénti ÁSZF
 * (`ventpay:set-tenant-terms vemoa --url=…/aszf/vemoa/1.0`) és a Stripe
 * Public details → Terms of service mezője ezekre mutat.
 */
it('a hatályos ÁSZF a /aszf címen: magyar, nyomtatható, a szolgáltató adataival', function () {
    $response = $this->get('/aszf');

    $response->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('<html lang="hu">', false)
        ->assertSee('Általános Szerződési Feltételek')
        ->assertSee('Venture CO Group Kft.')
        ->assertSee('support@ventureco.group')
        ->assertSee('HU32687062')
        ->assertSee('1.0 verzió')
        ->assertSee('2026-10-28')
        ->assertSee('https://pay.ventureco.app/aszf/1.0', false)
        ->assertSee('@media print', false);
});

it('a verziózott állandó cím ugyanazt a szöveget adja', function () {
    $current = $this->get('/aszf')->assertOk()->getContent();
    $pinned = $this->get('/aszf/1.0')->assertOk()->getContent();

    expect($pinned)->toBe($current);
});

it('a Vemoa-melléklet a /aszf/vemoa címen, a teljes ÁSZF-fel együtt', function () {
    $this->get('/aszf/vemoa')->assertOk()
        ->assertSee('C. melléklet — A Vemoa-előfizetés különös feltételei')
        ->assertSee('support@vemoa.app')
        ->assertSee('https://vemoa.app/aszf/szolgaltatoknak', false)
        ->assertSee('4 990 Ft')
        // a melléklet az ÁSZF része: ugyanazon az oldalon olvasható és nyomtatható
        ->assertSee('5.5. ')
        ->assertSee('https://pay.ventureco.app/aszf/vemoa/1.0', false);

    expect($this->get('/aszf/vemoa/1.0')->assertOk()->getContent())
        ->toBe($this->get('/aszf/vemoa')->getContent());
});

it('a közzétett szövegben nincs belső megjegyzés és kitöltetlen hely', function (string $path) {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect($html)->not->toContain('KITÖLTENDŐ')
        ->not->toContain('ELLENŐRIZENDŐ')
        ->not->toContain('jogász ellenőrzi')
        ->not->toContain('Belső megjegyzés')
        ->not->toContain('B. melléklet — a fizetési oldal szövegei')
        ->not->toContain('docs/jog/');
})->with(['/aszf', '/aszf/1.0', '/aszf/vemoa', '/aszf/vemoa/1.0', '/aszf/1.1', '/aszf/vemoa/1.1']);

it('nincs süti, nincs szkript, nincs harmadik feles erőforrás', function (string $path) {
    $response = $this->get($path)->assertOk();

    expect($response->headers->getCookies())->toBe([])
        ->and((string) $response->getContent())->not->toContain('<script')
        ->not->toContain('<link')
        ->not->toContain('<img')
        ->and((string) $response->headers->get('Content-Security-Policy'))
        ->toContain("default-src 'none'")
        ->toContain("frame-ancestors 'none'");
})->with(['/aszf', '/aszf/1.0', '/aszf/vemoa', '/aszf/vemoa/1.0', '/aszf/1.1', '/aszf/vemoa/1.1']);

it('ismeretlen verzió 404', function (string $path) {
    $this->get($path)->assertNotFound();
})->with(['/aszf/0.9', '/aszf/vemoa/2.0', '/aszf/ismeretlen']);

it('egy közzétett változat szövege soha nem változik — új szöveg új verzió', function () {
    // Az elfogadott mandátum a verziót nevezi meg; ha a mögötte álló szöveg
    // csendben változna, a vita idején más szöveget mutatnánk, mint amit a
    // vevő elfogadott. Javítás = új fájl, új verzió, új `current` — és új
    // sor ebben a listában. A konfiguráció MINDEN közzétett változata itt
    // van: egy rögzítetlen változat elbuktatja a tesztet.
    $pinned = [
        'resources/legal/aszf/1.0.md' => PUBLISHED_ASZF_1_0,
        'resources/legal/aszf-vemoa/1.0.md' => PUBLISHED_ASZF_VEMOA_1_0,
        'resources/legal/aszf/1.1.md' => PUBLISHED_ASZF_1_1,
        'resources/legal/aszf-vemoa/1.1.md' => PUBLISHED_ASZF_VEMOA_1_1,
    ];

    $published = [];
    foreach (config('ventpay.legal.documents') as $document) {
        foreach ($document['versions'] as $version) {
            $published[$version['file']] = hash_file('sha256', base_path($version['file']));
        }
    }

    ksort($published);
    ksort($pinned);

    expect($published)->toBe($pinned);
});

it('minden beemelt ÁSZF-változat létezik', function () {
    foreach (config('ventpay.legal.documents') as $document) {
        foreach ($document['versions'] as $version) {
            foreach ($version['includes'] ?? [] as $included => $includedVersion) {
                expect(config("ventpay.legal.documents.{$included}.versions"))->toHaveKey($includedVersion);
            }
        }
    }
});

it('a mandátumszöveg, az elfogadó mondat és a közzétett hatályos ÁSZF ugyanazt a verziót nevezi', function () {
    $version = config('ventpay.payments.terms.version');

    expect($version)->toBe(config('ventpay.legal.documents.aszf.current'))
        ->and(config('ventpay.payments.checkout_mandate.with_terms.text'))->toContain("(version {$version})")
        ->and(config('ventpay.payments.terms.acceptance_text'))->toContain('(version :version)');
});

it('a válasz nyelve magyar, a böngésző nyelvétől függetlenül', function () {
    $this->get('/aszf', ['Accept-Language' => 'en'])->assertOk()->assertHeader('Content-Language', 'hu');
});

it('a hatályos változat a konfigurációban közzétett változat', function () {
    foreach (config('ventpay.legal.documents') as $document) {
        expect($document['versions'])->toHaveKey($document['current']);
    }

    expect(config('ventpay.payments.terms.version'))->toBe('1.0');
});

it('a melléklet közzétett változata a saját ÁSZF-változatát rögzíti, nem a dokumentumét', function () {
    // A `/aszf/vemoa/1.0` címet a Vemoa-mandátum nevezi meg: egy későbbi
    // melléklet-változat (más ÁSZF-fel) nem változtathatja meg, mit mutat.
    expect(config('ventpay.legal.documents.aszf-vemoa.versions')['1.0']['includes'])->toBe(['aszf' => '1.0'])
        ->and(config('ventpay.legal.documents.aszf-vemoa'))->not->toHaveKey('includes');

    $this->get('/aszf/vemoa/1.0')->assertOk()
        ->assertSee('Általános Szerződési Feltételek — fizetős előfizetések (1.0 verzió)')
        ->assertSee('Állandó cím: <a href="https://pay.ventureco.app/aszf/1.0">', false);
});

it('hibás beemelés hangos hiba, nem csendes 404 a mandátumban nevezett címen', function () {
    $versions = config('ventpay.legal.documents.aszf-vemoa.versions');
    $versions['1.0']['includes'] = ['nincs-ilyen' => '1.0'];
    config()->set('ventpay.legal.documents.aszf-vemoa.versions', $versions);

    $this->withoutExceptionHandling();
    $this->get('/aszf/vemoa/1.0');
})->throws(LogicException::class);

it('az 1.1 közzétett, de nem hatályos: az Elavont nevezi meg, és a saját ÁSZF-változatát foglalja magában', function () {
    $this->get('/aszf')->assertOk()->assertSee('1.0 verzió');

    $this->get('/aszf/1.1')->assertOk()
        ->assertSee('Elavon Financial Services DAC')
        ->assertSee('IE9568650O')
        ->assertSee('NOVOPAYMENT Kft.')
        ->assertSee('Stripe Payments Europe Ltd.');

    $this->get('/aszf/vemoa/1.1')->assertOk()
        ->assertSee('C. melléklet — A Vemoa-előfizetés különös feltételei')
        ->assertSee('Elavon-kereskedői fiókjába')
        ->assertSee('https://pay.ventureco.app/aszf/1.1', false)
        ->assertSee('(1.1 verzió)');
});

<?php

declare(strict_types=1);

// The sha256 of each published version's source. Changing one of these is
// changing a contract customers accepted: publish a new version instead.
const PUBLISHED_ASZF_1_0 = '17828cf035e219a1bd3f5cf6721c52682a55eb1bb420c082a5c41c744f565cb9';
const PUBLISHED_ASZF_VEMOA_1_0 = '004021f77dfd35d878bce81b5cd1a8b977f29c1ed0843a9467450e4affafe55d';

// 1.1 (2026-11-01): Elavon as a choosable payment partner. Published, not
// current — making it current is the owner's act (HUMAN-QUEUE #144).
// Corrected 2026-11-02 (owner's answers to the lawyer's questions: NOVOPAYMENT
// Kft. is Elavon's „értékesítő”, the Vemoa annex C.3.3 gives 15 days) BEFORE
// its first release: v1.22.0 was never tagged, never deployed, so no one could
// read or accept the earlier text. From its release on, it is fixed like 1.0.
const PUBLISHED_ASZF_1_1 = 'be9d8cce791da8abd53a2070dadf94c89a42250cb94fc9b03929bd6f9989a3af';
const PUBLISHED_ASZF_VEMOA_1_1 = '26dd94c50d1b9d6298374bf68793701ef1678b8ebde872da6171a0334e0d0d94';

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

it('az 1.1 a NOVOPAYMENT Kft.-t az Elavon értékesítőjének nevezi, és a Vemoa-előfizetés díjváltozására 15 napot ad (2026-11-02)', function () {
    $aszf = (string) file_get_contents(base_path('resources/legal/aszf/1.1.md'));
    $annex = (string) file_get_contents(base_path('resources/legal/aszf-vemoa/1.1.md'));

    expect($aszf)->toContain('magyarországi értékesítője a **NOVOPAYMENT Kft.**')
        ->and($annex)->toContain('az Elavon magyarországi értékesítője, a NOVOPAYMENT Kft.')
        ->and($annex)->toContain('legalább **15 nappal** a hatálybalépés előtt')
        ->and($annex)->not->toContain('legalább 30 nappal előtte értesítés');
    foreach ([$aszf, $annex] as $text) {
        expect(mb_stripos($text, 'viszontelad'))->toBeFalse();
    }
    // The general ÁSZF keeps its 30 days for every other service: only the annex differs, and the annex prevails.
    expect($aszf)->toContain('legalább **30 nappal** a hatálybalépés előtt értesíti')
        ->and($annex)->toContain('a Vemoa-előfizetésre ez a melléklet az irányadó');
});

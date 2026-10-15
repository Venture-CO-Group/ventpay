<?php

declare(strict_types=1);

use App\Modules\Webhooks\Infrastructure\DnsOutboundAddresses;

/**
 * Az egyetlen hely a rendszerben, ahol MÁS választja meg, hova küldünk kérést.
 *
 * Őrizetlenül egy webhook-végpont kérés-hamisítási primitív, válasz-csatornával:
 * a felhő metaadat-szolgáltatása, a saját adatbázis-portunk, bármi a belső
 * hálózaton — és a hibás kézbesítés válasz-részlete visszaadja a választ annak,
 * aki kérte.
 *
 * Literál címeken mérve, hogy ne kelljen feloldani: az `assertDeliverable`
 * ugyanazt az utat járja IP-re és névre, csak a feloldás marad ki.
 */
function refuses(string $url): void
{
    expect(fn () => (new DnsOutboundAddresses)->assertDeliverable($url))
        ->toThrow(InvalidArgumentException::class);
}

it('a felhő METAADAT-szolgáltatását nem engedi', function () {
    // A legértékesebb belső cím: innen szokás IAM-hitelesítőt olvasni. A PHP
    // saját tartomány-szűrője a 169.254/16-ot NEM tekinti privátnak, tehát ez
    // az a sor, ami egyedül nem lenne elég.
    refuses('https://169.254.169.254/latest/meta-data/iam/security-credentials/');
});

it('a SAJÁT gépünket nem engedi', function () {
    refuses('https://127.0.0.1:5444/');
    refuses('https://localhost/hook');
    refuses('https://[::1]/hook');
});

it('a BELSŐ hálózatot nem engedi', function () {
    refuses('https://10.0.0.7/internal/admin');
    refuses('https://192.168.1.10/hook');
    refuses('https://172.16.5.5/hook');
    refuses('https://100.64.0.1/hook');
    refuses('https://svc.internal/hook');
});

it('a HITELESÍTŐT az URL-ben nem engedi', function () {
    // Egy URL-ben lévő jelszó bekerül az auditba, a logokba és a support
    // képernyőképeibe — és az audit append-only, tehát az „örökre" szó szerinti.
    refuses('https://user:pass@ventsign.example/hook');
});

it('a NEM HTTPS sémát nem engedi', function () {
    refuses('http://ventsign.example/hook');
    refuses('ftp://ventsign.example/hook');
    refuses('file:///etc/passwd');
    refuses('https:///nincs-host');
});

function allows(string $url): void
{
    (new DnsOutboundAddresses)->assertDeliverable($url);

    // Az őr némán tér vissza, ha rendben van; az állítás az, hogy NEM dobott.
    expect($url)->toStartWith('https://');
}

it('a NYILVÁNOS címet engedi', function () {
    // 93.184.216.34 — az example.com dokumentációs címe, nyilvános tartományban.
    // Enélkül egy mindent elutasító őr mellett is zöld lenne az egész fájl.
    allows('https://93.184.216.34/hook');
});

it('az IPv4-et HORDOZÓ IPv6 alakokat sem engedi', function () {
    // A PHP szűrője a natív privát v6 tartományokat elutasítja, és ott meg is
    // áll — egy fordítási prefix, ami privát v4 címet burkol, átsétál rajta.
    // `64:ff9b::7f00:1` NAT64 mögött 127.0.0.1, és mindenen átment.
    refuses('https://[64:ff9b::7f00:1]/hook');
    refuses('https://[2002:7f00:1::]/hook');
    refuses('https://[::ffff:127.0.0.1]/hook');
});

it('a DECIMÁLIS hosztot szándékosan utasítja el', function () {
    // `https://2130706433/` a cURL-nek 127.0.0.1, egy resolvernek értelmetlen.
    // Eddig azért bukott el, mert a feloldás nem talált semmit — egy véletlen,
    // nem garancia.
    refuses('https://2130706433/hook');
});

it('a FELOLDÁS minden címét nézi, nem csak az elsőt', function () {
    // Egy név, aminek egy publikus ÉS egy loopback rekordja van, a szokásos
    // módja annak, hogy egy első válaszig jutó ellenőrzést megkerüljenek.
    $guard = new DnsOutboundAddresses(fn (): array => [
        ['ip' => '93.184.216.34'],
        ['ip' => '127.0.0.1'],
    ]);

    expect(fn () => $guard->assertDeliverable('https://ketarcu.example/hook'))
        ->toThrow(InvalidArgumentException::class);
});

it('a FELOLDHATATLAN nevet elutasítja', function () {
    $guard = new DnsOutboundAddresses(fn (): false => false);

    expect(fn () => $guard->assertDeliverable('https://nincs-ilyen.example/hook'))
        ->toThrow(InvalidArgumentException::class);
});

/*
 * HUMAN-QUEUE #102: a kapcsolat az ELLENŐRZÖTT címre megy, nem egy második
 * feloldás válaszára — különben a név az ellenőrzés és a küldés között
 * átállítható 127.0.0.1-re (DNS rebinding).
 */
it('a nevet egyszer oldja fel, és az ellenőrzött címet rögzíti a kapcsolathoz', function () {
    $lookups = 0;
    $addresses = new DnsOutboundAddresses(function (string $name) use (&$lookups): array {
        $lookups++;

        return [['ip' => '93.184.216.34']];
    });

    expect($addresses->pinFor('https://hooks.example.com/ventpay'))->toBe('hooks.example.com:443:93.184.216.34')
        ->and($addresses->pinFor('https://hooks.example.com:8443/ventpay'))->toBe('hooks.example.com:8443:93.184.216.34')
        ->and($lookups)->toBe(2);
});

it('IPv6 címet szögletes zárójelben rögzít; literál címnél nincs mit rögzíteni', function () {
    $addresses = new DnsOutboundAddresses(fn (string $name): array => [['ipv6' => '2606:2800:220:1:248:1893:25c8:1946'], ['ip' => '93.184.216.34']]);

    // Mindkét ellenőrzött cím, hogy a v6/v4 tartalék megmaradjon.
    expect($addresses->pinFor('https://hooks.example.com/'))->toBe('hooks.example.com:443:[2606:2800:220:1:248:1893:25c8:1946],93.184.216.34')
        ->and($addresses->pinFor('https://93.184.216.34/'))->toBeNull();
});

it('a rögzítés ugyanazt az őrt futtatja: belső címre nem ad rögzítést', function () {
    $addresses = new DnsOutboundAddresses(fn (string $name): array => [['ip' => '93.184.216.34'], ['ip' => '127.0.0.1']]);

    expect(fn () => $addresses->pinFor('https://hooks.example.com/'))->toThrow(InvalidArgumentException::class, '127.0.0.1');
});

it('nem ASCII hostnévre nem ad rögzítést — a cURL átírná, és a rögzítés nem illeszkedne (#102 review)', function () {
    $addresses = new DnsOutboundAddresses(fn (string $name): array => [['ip' => '93.184.216.34']]);

    expect(fn () => $addresses->pinFor('https://bücher.de/hook'))->toThrow(InvalidArgumentException::class, 'plain ASCII');
});

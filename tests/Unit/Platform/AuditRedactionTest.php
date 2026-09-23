<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditRedaction;

/**
 * Amit a kitakarás a mezőnéven TÚL is megfog.
 *
 * A review próbával mutatta meg, hogy a csak-kulcsnév szabály négy alakon
 * átenged. Ma egyik író sem állít elő ilyet — de az olvasási oldal azt ígéri,
 * hogy egy újabb szabály ott még hat, és egy ígéret, ami csak a mai írókra
 * igaz, a következő íróig ígéret.
 */
it('a lista-alakú változásban a mezőnév egy SZOMSZÉD értékben áll — azt is fogja', function () {
    $out = AuditRedaction::apply(['changes' => [['field' => 'password', 'new' => 'X-titok', 'old' => 'Y-titok']]]);

    expect(json_encode($out))->not->toContain('X-titok')->not->toContain('Y-titok')->toContain('password');
});

it('egy JSON-t tartalmazó sztring belsejét is kitakarja', function () {
    $out = AuditRedaction::apply(['payload' => '{"api_key":"X-titok","plan":"pro"}']);

    expect(json_encode($out))->not->toContain('X-titok')->toContain('pro');
});

it('a credential és a passphrase is tiltott', function (string $field) {
    expect(AuditRedaction::apply([$field => 'X-titok'])[$field])->toBe(AuditRedaction::PLACEHOLDER);
})->with(['credentials', 'aws_credential', 'passphrase', 'key_passphrase']);

it('az URL-be írt jelszót és a tiltott nevű query-paramétert kivágja', function () {
    $out = AuditRedaction::apply([
        'url' => 'https://anna:X-titok@hooks.example.test/in?token=Y-titok&tenant=alpha',
    ]);

    expect($out['url'])->not->toContain('X-titok')->not->toContain('Y-titok')
        ->toContain('hooks.example.test')->toContain('tenant=alpha');
});

it('a hosszú értéket KARAKTERHATÁRON vágja, és a vágás nem ismétlődik', function () {
    $once = AuditRedaction::apply(['reason' => str_repeat('a', 499).str_repeat('é', 10)]);

    expect(mb_check_encoding($once['reason'], 'UTF-8'))->toBeTrue()
        ->and(AuditRedaction::redact($once))->toBe($once);
});

it('a redact() CSAK kitakar, nem vág', function () {
    $long = str_repeat('é', 400);

    expect(AuditRedaction::redact(['reason' => $long, 'secret' => 'x']))
        ->toBe(['reason' => $long, 'secret' => AuditRedaction::PLACEHOLDER]);
});

it('a LAPOS adatban álló név nem takarja ki a szomszédait — a katalógus valódi alakja', function () {
    // Az S1-javításom első alakja minden szinten elsült, ahol `name` vagy
    // `key` kulcs volt tiltott szóval — és a katalógus pontosan ilyet ír. Az
    // „API Token Pack" csomag létrehozásából így a termék- és a plan-kulcs
    // `[redacted]` lett, az ÍRÁSI úton, egy nyolc évig módosíthatatlan
    // naplóban. Ami ott elveszett, az bizonyítéknak is elveszett.
    $catalogue = ['product_key' => 'ai', 'plan_key' => 'tokens-10k', 'name' => 'API Token Pack'];
    $customer = ['name' => 'Secret Garden Kft.', 'email' => 'a@b.test', 'amount_minor' => 1000];

    expect(AuditRedaction::apply($catalogue))->toBe($catalogue)
        ->and(AuditRedaction::apply($customer))->toBe($customer)
        ->and(AuditRedaction::redact($catalogue))->toBe($catalogue);
});

it('egy lista eleme csak akkor takar, ha tényleg változást ír le', function () {
    // `field` + egy érték-kulcs: ez egy változás leírása. `field` egyedül,
    // érték-kulcs nélkül, nem az.
    $described = AuditRedaction::apply([['field' => 'password', 'new' => 'X-titok']]);
    $bare = AuditRedaction::apply([['field' => 'password_hint_shown', 'count' => 3]]);

    expect(json_encode($described))->not->toContain('X-titok')
        ->and($bare)->toBe([['field' => 'password_hint_shown', 'count' => 3]]);
});

it('a JSON-string BÁJTRA ugyanaz marad, ha nem volt benne mit kitakarni', function (string $json) {
    // Az írási út nem írhatja át azt, amit nem kell kitakarnia: `[1, 2, 3]`
    // nem lehet `[1,2,3]`, egy nagy szám nem veszthet pontosságot, egy üres
    // objektum nem válhat üres listává.
    expect(AuditRedaction::apply(['payload' => $json])['payload'])->toBe($json);
})->with([
    'szóközös lista' => '[1, 2, 3]',
    'nagy egész' => '{"n":12345678901234567890}',
    'üres objektum' => '{}',
    'ékezet escape-elve' => '{"v":"é"}',
]);

it('ha a JSON-stringben VAN titok, a nagy szám akkor sem veszít pontosságot', function () {
    $out = AuditRedaction::apply(['payload' => '{"api_key":"X-titok","n":12345678901234567890}']);

    expect($out['payload'])->not->toContain('X-titok')->toContain('12345678901234567890');
});

it('egy tétellista `name` mezője nem takarja ki a tétel értékét', function () {
    // Ugyanaz a túlkitakarás lista-alakban: egy tételsor NEVE nem egy
    // változás mezőneve. Ezért nincs a `name` és a `key` a névkulcsok között.
    $items = [['name' => 'API Token Pack', 'value' => 1000], ['key' => 'secret-santa-promo', 'value' => 1]];

    expect(AuditRedaction::apply(['lines' => $items]))->toBe(['lines' => $items]);
});

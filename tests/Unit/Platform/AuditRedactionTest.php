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

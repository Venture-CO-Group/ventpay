<?php

declare(strict_types=1);

use Tests\Support\Sdk\OpenApiTypeScript;

/**
 * Az SDK típusai az OpenAPI-leírásból származnak (M5.2b; tulajdonosi döntés
 * 2026-09-24): a ventPay generálja őket, az SDK-repó ezt a fájlt veszi át.
 *
 * Ha a leírás változik, és a típusfájl nem — vagy fordítva, valaki kézzel
 * írja át a generált fájlt —, ez a teszt bukik. A javítás mindig `make
 * sdk-types`, soha nem a teszt lazítása.
 */
it('az sdk/ventpay-v1.ts bitre az OpenAPI-leírásból generált alak', function () {
    $committed = (string) file_get_contents(base_path('sdk/ventpay-v1.ts'));
    $generated = OpenApiTypeScript::fromFile(base_path('docs/openapi/ventpay-v1.yaml'));

    expect($committed)->toBe($generated, 'Az SDK-típusok elcsúsztak az OpenAPI-leírástól — futtasd: make sdk-types');
});

it('a típusfájl a leírás hash-ét hordozza — az SDK-repó ebből látja, melyik változatot vette át', function () {
    $hash = hash('sha256', (string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml')));

    expect((string) file_get_contents(base_path('sdk/ventpay-v1.ts')))->toContain("VENTPAY_OPENAPI_SHA256 = '{$hash}'");
});

it('pénzösszeg nem lehet float-szerű szám a típusokban — minden amount_minor egész, és a Money egy objektum', function () {
    $types = (string) file_get_contents(base_path('sdk/ventpay-v1.ts'));

    expect($types)->toContain('export interface Money')
        ->and($types)->toMatch('/amount_minor: number/');
});

it('ismeretlen séma-szerkezetre a generátor nem talál ki típust, hanem megáll', function () {
    $path = tempnam(sys_get_temp_dir(), 'openapi').'.yaml';
    file_put_contents($path, "openapi: 3.1.0\npaths: {}\ncomponents:\n  schemas:\n    Weird:\n      oneOf:\n        - type: string\n        - type: integer\n");

    expect(fn () => OpenApiTypeScript::fromFile($path))->toThrow(RuntimeException::class);
});

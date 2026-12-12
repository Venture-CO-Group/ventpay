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

it('egy INLINE kérés- vagy válasz-mező átnevezése is megváltoztatja a típusfájlt — a drift-teszt nem vak rájuk', function () {
    $spec = (string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml'));
    $original = OpenApiTypeScript::fromFile(base_path('docs/openapi/ventpay-v1.yaml'));

    // The breaking rename the contract guard tried: an inline request field of
    // /tokens/consume. Before operation types were generated this changed
    // nothing in the output.
    expect(substr_count($spec, 'consumption_key'))->toBeGreaterThan(0);
    $path = tempnam(sys_get_temp_dir(), 'openapi').'.yaml';
    file_put_contents($path, str_replace('consumption_key', 'idempotent_ref', $spec));

    expect(OpenApiTypeScript::fromFile($path))->not->toBe($original)
        ->and(OpenApiTypeScript::fromFile($path))->toContain('idempotent_ref');
});

it('minden műveletnek van válasz-típusa, és akinek törzse van, kérés-típusa is', function () {
    $types = (string) file_get_contents(base_path('sdk/ventpay-v1.ts'));

    foreach (['getEntitlements', 'getTokenBalance', 'consumeTokens', 'purchaseTokens', 'recordUsage', 'listPlans', 'createCoupon'] as $operation) {
        expect($types)->toContain('export type '.ucfirst($operation).'Response');
    }

    expect($types)->toContain('export type ConsumeTokensRequest')
        ->and($types)->toContain('export interface GetEntitlementsParams');
});

it('a $ref-fel megosztott útvonal-paraméterek is típust kapnak — és a típusuk változása látszik', function () {
    $types = (string) file_get_contents(base_path('sdk/ventpay-v1.ts'));

    foreach (['PreviewSubscriptionChange', 'ChangeSubscriptionPlan'] as $op) {
        expect($types)->toMatch('/export interface '.$op.'Params \\{[^}]*subscription: string/s');
    }
    foreach (['ShowPlanVersion', 'AddPrice', 'SetPlanVersionFeature', 'PublishPlanVersion'] as $op) {
        expect($types)->toMatch('/export interface '.$op.'Params \\{[^}]*version: string/s');
    }

    // The contract guard's probe: the shared parameter's type changes.
    $spec = (string) file_get_contents(base_path('docs/openapi/ventpay-v1.yaml'));
    $changed = preg_replace('/(PlanVersionId:\\n(?:\\s+.*\\n)*?\\s+schema:\\n\\s+)type: string/', '$1type: integer', $spec, 1);
    expect($changed)->not->toBe($spec);
    $path = tempnam(sys_get_temp_dir(), 'openapi').'.yaml';
    file_put_contents($path, $changed);

    expect(OpenApiTypeScript::fromFile($path))->not->toBe(OpenApiTypeScript::fromFile(base_path('docs/openapi/ventpay-v1.yaml')));
});

it('egy feloldhatatlan paraméter-hivatkozásra a generátor megáll', function () {
    $path = tempnam(sys_get_temp_dir(), 'openapi').'.yaml';
    file_put_contents($path, "openapi: 3.1.0\ncomponents:\n  schemas: {}\npaths:\n  /x:\n    get:\n      operationId: getX\n      parameters:\n        - \$ref: '#/components/parameters/Missing'\n      responses: {}\n");

    expect(fn () => OpenApiTypeScript::fromFile($path))->toThrow(RuntimeException::class);
});

it('egy nullázható enum a null-t egyszer írja ki, akkor is, ha az enum maga is felsorolja (V5a review)', function () {
    $generated = OpenApiTypeScript::fromFile(base_path('docs/openapi/ventpay-v1.yaml'));

    expect($generated)->not->toContain('| null | null')
        ->and($generated)->toContain("locale?: 'en' | 'hu' | 'de' | 'fr' | 'it' | 'es' | 'ru' | null");
});

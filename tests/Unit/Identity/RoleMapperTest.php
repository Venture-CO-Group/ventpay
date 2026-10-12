<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\RoleMapper;

/**
 * @param  list<string>  $roles
 * @return array<string, mixed>
 */
function role_claims(array $roles): array
{
    return [
        'sub' => 'sso-1',
        'email' => 'anna@alpha.test',
        'name' => 'Anna',
        'resource_access' => [
            'ventpay' => ['roles' => $roles],
            'ventmail' => ['roles' => ['admin']],
        ],
    ];
}

function role_mapper(): RoleMapper
{
    return new RoleMapper('ventpay', ['owner', 'admin', 'finance', 'support', 'readonly']);
}

it('a ventpay kliens szerepköreit veszi át', function () {
    expect(role_mapper()->map(role_claims(['admin', 'finance'])))
        ->toBe(['admin', 'finance']);
});

it('más kliens szerepköreit nem veszi át', function () {
    $claims = role_claims([]);
    $claims['resource_access']['ventmail']['roles'] = ['owner'];

    expect(role_mapper()->map($claims))->toBe([]);
});

it('az ismeretlen szerepkört eldobja', function () {
    expect(role_mapper()->map(role_claims(['admin', 'wizard', 'root'])))
        ->toBe(['admin']);
});

it('a szerepköröket egyszer adja vissza, rögzített sorrendben', function () {
    expect(role_mapper()->map(role_claims(['finance', 'admin', 'finance'])))
        ->toBe(['admin', 'finance']);
});

it('hiányzó resource_access esetén nincs szerepkör', function () {
    expect(role_mapper()->map(['sub' => 'sso-1']))->toBe([]);
});

it('rossz alakú claim esetén nincs szerepkör, nem hiba', function (mixed $roles) {
    $claims = role_claims([]);
    $claims['resource_access']['ventpay']['roles'] = $roles;

    expect(role_mapper()->map($claims))->toBe([]);
})->with([
    'string' => 'admin',
    'null' => null,
    'number' => 42,
    'nested' => [[['admin']]],
]);

it('a ventSSO-ban kiosztott superadmin / finance / viewer a ventPay szerepköreire képződik', function () {
    // A deploy-prompt szerepkörnevei (superadmin, finance, viewer) a ventSSO
    // kliens-szerepkörei; a ventPay rangsora owner…readonly. Az alias a
    // konfigurációban él, nem a kódban, és csak ismert célra mutathat.
    $mapper = new RoleMapper('ventpay', ['owner', 'admin', 'finance', 'support', 'readonly'], [
        'superadmin' => 'owner',
        'viewer' => 'readonly',
    ]);

    $claims = fn (array $roles) => ['resource_access' => ['ventpay' => ['roles' => $roles]]];

    expect($mapper->map($claims(['superadmin'])))->toBe(['owner'])
        ->and($mapper->map($claims(['finance'])))->toBe(['finance'])
        ->and($mapper->map($claims(['viewer'])))->toBe(['readonly'])
        ->and($mapper->map($claims(['viewer', 'superadmin'])))->toBe(['owner', 'readonly'])
        ->and($mapper->map($claims(['root'])))->toBe([]);
});

it('ismeretlen célra mutató alias konfigurációs hiba, nem csendes jogosultság', function () {
    new RoleMapper('ventpay', ['owner', 'readonly'], ['superadmin' => 'god']);
})->throws(InvalidArgumentException::class);

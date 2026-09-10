<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\RoleMapper;

/**
 * @param  list<string>  $roles
 * @return array<string, mixed>
 */
function sso_claims(array $roles): array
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

function mapper(): RoleMapper
{
    return new RoleMapper('ventpay', ['owner', 'admin', 'finance', 'support', 'readonly']);
}

it('a ventpay kliens szerepköreit veszi át', function () {
    expect(mapper()->map(sso_claims(['admin', 'finance'])))
        ->toBe(['admin', 'finance']);
});

it('más kliens szerepköreit nem veszi át', function () {
    $claims = sso_claims([]);
    $claims['resource_access']['ventmail']['roles'] = ['owner'];

    expect(mapper()->map($claims))->toBe([]);
});

it('az ismeretlen szerepkört eldobja', function () {
    expect(mapper()->map(sso_claims(['admin', 'wizard', 'root'])))
        ->toBe(['admin']);
});

it('a szerepköröket egyszer adja vissza, rögzített sorrendben', function () {
    expect(mapper()->map(sso_claims(['finance', 'admin', 'finance'])))
        ->toBe(['admin', 'finance']);
});

it('hiányzó resource_access esetén nincs szerepkör', function () {
    expect(mapper()->map(['sub' => 'sso-1']))->toBe([]);
});

it('rossz alakú claim esetén nincs szerepkör, nem hiba', function (mixed $roles) {
    $claims = sso_claims([]);
    $claims['resource_access']['ventpay']['roles'] = $roles;

    expect(mapper()->map($claims))->toBe([]);
})->with([
    'string' => 'admin',
    'null' => null,
    'number' => 42,
    'nested' => [[['admin']]],
]);

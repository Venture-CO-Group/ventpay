<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;

/*
 * M7.8a (ADR 0014): what a sealed secret is bound to — the tenant, the world,
 * the kind of account, the account and the slot. Anything that is not exactly
 * one of those refuses here, at construction, rather than binding a secret to
 * a spelling it will never be opened under.
 */
const BINDING_TENANT = '00000000-0000-7000-8000-00000000000a'; // a hex letter in it, so the upper-case case below differs
const BINDING_ACCOUNT = '00000000-0000-7000-8000-0000000000a1';

it('carries the five parts', function () {
    $binding = new SecretBinding(BINDING_TENANT, Mode::Test, SecretBinding::GATEWAY, BINDING_ACCOUNT, 'api_key');

    expect($binding->tenantId)->toBe(BINDING_TENANT)
        ->and($binding->world)->toBe(Mode::Test)
        ->and($binding->owner)->toBe('gateway')
        ->and($binding->accountId)->toBe(BINDING_ACCOUNT)
        ->and($binding->slot)->toBe('api_key');
});

it('knows exactly two kinds of owner', function () {
    expect(SecretBinding::OWNERS)->toBe(['gateway', 'invoicer'])
        ->and(fn () => new SecretBinding(BINDING_TENANT, Mode::Test, 'merchant', BINDING_ACCOUNT, 'api_key'))
        ->toThrow(InvalidArgumentException::class);
});

it('refuses ids that are not a canonical lower-case uuid', function (string $tenant, string $account) {
    expect(fn () => new SecretBinding($tenant, Mode::Test, 'gateway', $account, 'api_key'))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'upper case tenant' => [strtoupper(BINDING_TENANT), BINDING_ACCOUNT],
    'not a uuid tenant' => ['tenant-1', BINDING_ACCOUNT],
    'separator in the account' => [BINDING_TENANT, BINDING_ACCOUNT.'|x'],
    'empty account' => [BINDING_TENANT, ''],
]);

it('refuses a slot that is not a short snake_case word', function (string $slot) {
    expect(fn () => new SecretBinding(BINDING_TENANT, Mode::Test, 'gateway', BINDING_ACCOUNT, $slot))
        ->toThrow(InvalidArgumentException::class);
})->with(['', 'Api_Key', 'api key', 'api|key', 'a-b', str_repeat('a', 33), '1api']);

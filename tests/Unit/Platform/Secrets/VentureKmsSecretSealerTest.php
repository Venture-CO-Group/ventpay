<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Secrets\VentureKmsSecretSealer;
use Venture\Crypto\VentureCrypto;
use Venture\Kms\KeyRing;

/*
 * M7.8a, P2 (ADR 0014): known-answer tests of the adapter with ventPay's own
 * aad scheme, on the REAL crypto-core library.
 *
 * tests/Fixtures/kms/sealed-secret-v2.json is venture-kms's kat/sealed-secret-v2.json
 * (PR #6, 1393ab6), copied byte for byte: made once by an independent
 * generator (libsodium + hash_hkdf), public values derived from labels, never
 * regenerated to follow the code (CLAUDE.md 4.14). A test that needs the
 * library skips only where there is none — and fails, not skips, where
 * VENTPAY_REQUIRE_CRYPTO_CORE says the job must have it (the CI quality job).
 */
function kms_kat(): array
{
    return json_decode((string) file_get_contents(dirname(__DIR__, 3).'/Fixtures/kms/sealed-secret-v2.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @param list<string> $kids */
function kat_sealer(array $kids, string $active): VentureKmsSecretSealer
{
    $kat = kms_kat();
    $roots = [];
    foreach ($kids as $kid) {
        $roots[$kid] = base64_decode($kat['roots'][$kid], true);
    }

    return new VentureKmsSecretSealer(new VentureCrypto(require_crypto_core()), KeyRing::fromEntries($roots, $active));
}

/**
 * The account of a vector, read from its fixed aad
 * (`ventpay:connector-secret:v1|{tenant}|{world}|{kind}|{account}|{slot}`): never typed here, so the fixture stays the one source.
 */
function kat_account(string $name = 'tenant_k1'): string
{
    return explode('|', kms_kat()['sealed'][$name]['aad'])[4];
}

function kat_binding(string $name = 'tenant_k1'): SecretBinding
{
    $tenant = kms_kat()['sealed'][$name]['tenant'];

    return new SecretBinding($tenant['tenant_id'], Mode::fromLivemode($tenant['livemode']), 'gateway', kat_account($name), 'api_key');
}

it('(K1) opens the fixed vectors under the fixed ring, to the fixed plaintexts', function (string $name, string $kid) {
    $vector = kms_kat()['sealed'][$name];
    $sealer = kat_sealer(['k0', 'k1'], 'k1');

    expect($sealer->available())->toBeTrue()
        ->and($sealer->keyIdOf($vector['envelope']))->toBe($kid)
        ->and($sealer->open($vector['envelope'], kat_binding($name))->reveal())->toBe($vector['plaintext']);
})->with([['tenant_k0', 'k0'], ['tenant_k1', 'k1']]);

it('(K2) seals a secret that the fixed ring opens again, with a fresh data key every time', function () {
    $sealer = kat_sealer(['k0', 'k1'], 'k1');
    $binding = kat_binding();
    $secret = new Secret('rk_test_probe/with+base64=chars');

    $first = $sealer->seal($secret, $binding);
    $second = $sealer->seal($secret, $binding);

    expect($first)->not->toBe($second)
        ->and($sealer->keyIdOf($first))->toBe('k1')
        ->and($sealer->open($first, $binding)->reveal())->toBe($secret->reveal())
        ->and($sealer->open($second, $binding)->reveal())->toBe($secret->reveal())
        ->and($first)->not->toContain($secret->reveal());
});

it('(K4) refuses another tenant, world, kind, account or slot — the secret is bound to its row', function (string $name) {
    $sealer = kat_sealer(['k0', 'k1'], 'k1');
    $good = kms_kat()['sealed']['tenant_k1'];
    $tenant = $good['tenant']['tenant_id'];
    $account = kat_account();
    $binding = match ($name) {
        'other_tenant' => new SecretBinding('00000000-0000-7000-8000-000000000002', Mode::Test, 'gateway', $account, 'api_key'),
        'other_world' => new SecretBinding($tenant, Mode::Live, 'gateway', $account, 'api_key'),
        'other_kind' => new SecretBinding($tenant, Mode::Test, 'invoicer', $account, 'api_key'),
        'other_account' => new SecretBinding($tenant, Mode::Test, 'gateway', '00000000-0000-7000-8000-0000000000a2', 'api_key'),
        'other_slot' => new SecretBinding($tenant, Mode::Test, 'gateway', $account, 'webhook_key'),
    };

    expect(fn () => $sealer->open($good['envelope'], $binding))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->rewrap($good['envelope'], $binding))->toThrow(SealRefused::class);
})->with(['other_tenant', 'other_world', 'other_kind', 'other_account', 'other_slot']);

it('(K4) refuses what a forger can make of a valid envelope', function () {
    $sealer = kat_sealer(['k0', 'k1'], 'k1');
    $binding = kat_binding();
    $kat = kms_kat();

    foreach ($kat['forged'] as $forged) {
        expect(fn () => $sealer->open($forged['envelope'], $binding))->toThrow(SealRefused::class, 'could not be sealed or opened');
    }

    expect($kat['forged'])->not->toBeEmpty();
});

it('(K3) rewraps k0 to the active k1: the ct stays, only k1 opens it, and the old key is not needed for the result', function () {
    $kat = kms_kat();
    $from = $kat['sealed']['tenant_k0'];
    $both = kat_sealer(['k0', 'k1'], 'k1');
    $binding = kat_binding('tenant_k0');

    expect($both->needsRewrap($from['envelope']))->toBeTrue();

    $moved = $both->rewrap($from['envelope'], $binding);
    $ct = fn (string $sealed): string => json_decode((string) base64_decode($sealed, true), true)['ct'];

    expect($both->keyIdOf($moved))->toBe('k1')
        ->and($ct($moved))->toBe($ct($from['envelope']))
        ->and($both->needsRewrap($moved))->toBeFalse()
        ->and(kat_sealer(['k1'], 'k1')->open($moved, $binding)->reveal())->toBe($from['plaintext']);
    expect(fn () => kat_sealer(['k0'], 'k0')->open($moved, $binding))->toThrow(SealRefused::class);
});

it('knows its ring: the kids and the active one — never a key', function () {
    $sealer = kat_sealer(['k0', 'k1'], 'k1');

    expect($sealer->keyIds())->toBe(['k0', 'k1'])
        ->and($sealer->activeKeyId())->toBe('k1');

    ob_start();
    var_dump($sealer);
    $dump = (string) ob_get_clean();
    foreach (kms_kat()['roots'] as $key) {
        expect($dump)->not->toContain($key)->and($dump)->not->toContain(bin2hex((string) base64_decode($key, true)));
    }
});

it('opens nothing that is not an envelope: the one fixed refusal, with nothing in it', function () {
    $sealer = kat_sealer(['k0'], 'k0');

    expect(fn () => $sealer->open('not-an-envelope', kat_binding()))
        ->toThrow(SealRefused::class, 'the secret could not be sealed or opened');
});

it('seal() fails with the same one fixed refusal when the ring cannot seal (a root key of the wrong size)', function () {
    // Not reachable through KeyRing's own constructors (they refuse such a key); damaged here, in its private store,
    // to prove the seal() branch: whatever goes wrong inside, the caller gets the one refusal and no trace.
    $ring = KeyRing::fromEntries(['k0' => str_repeat("\x01", 32)], 'k0');
    $store = (new ReflectionProperty(KeyRing::class, 'store'))->getValue();
    $store[$ring] = ['k0' => 'short'];
    $sealer = new VentureKmsSecretSealer(new VentureCrypto(require_crypto_core()), $ring);

    try {
        $sealer->seal(new Secret('rk_test_cannot_be_sealed'), kat_binding());
        $this->fail('seal() must refuse.');
    } catch (SealRefused $e) {
        expect($e->getMessage())->toBe('the secret could not be sealed or opened')
            ->and($e->getMessage())->not->toContain('rk_test_cannot_be_sealed')
            ->and($e->getPrevious())->toBeNull();
    }
});

it('is a SecretSealer', function () {
    expect(kat_sealer(['k0'], 'k0'))->toBeInstanceOf(SecretSealer::class);
});

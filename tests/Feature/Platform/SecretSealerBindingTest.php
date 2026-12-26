<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Secrets\NullSecretSealer;
use App\Modules\Platform\Infrastructure\Secrets\SecretSealerFactory;
use App\Modules\Platform\Infrastructure\Secrets\VentureKmsSecretSealer;
use Illuminate\Support\Facades\Log;

/*
 * M7.8a, P3 (ADR 0014): with no library or no key ring the application still
 * boots, the whole suite still runs on zero credentials, and the sealer says
 * why it is not available — the Null path, never a half-working one.
 */
function sealer_binding(): SecretBinding
{
    return new SecretBinding('00000000-0000-7000-8000-000000000001', Mode::Test, 'gateway', '00000000-0000-7000-8000-0000000000a1', 'api_key');
}

function key_ring_spec(string ...$kids): string
{
    return implode(',', array_map(fn (string $kid): string => $kid.':'.base64_encode(hash('sha256', 'ventpay-m78-test/'.$kid, true)), $kids));
}

function configure_kms(?string $library, ?string $keys, ?string $active): void
{
    config(['ventpay.kms.library' => $library, 'ventpay.kms.keys' => $keys, 'ventpay.kms.active_kid' => $active]);
    app()->forgetInstance(SecretSealer::class);
}

it('is configured by default with nothing: no library, no ring', function () {
    expect(config('ventpay.kms'))->toHaveKeys(['library', 'keys', 'active_kid']);
});

it('binds the Null sealer when there is no library, and says so', function (?string $library) {
    configure_kms($library, key_ring_spec('k1'), 'k1');

    $sealer = app(SecretSealer::class);

    expect($sealer)->toBeInstanceOf(NullSecretSealer::class)
        ->and($sealer->available())->toBeFalse()
        ->and($sealer->unavailableReason())->toBe(SecretSealer::UNAVAILABLE_LIBRARY);
})->with([
    'not configured' => [null],
    'empty' => [''],
    'a path that is no file' => ['/nonexistent/libventure_crypto_core.so'],
    'a file that is not a library' => [dirname(__DIR__, 3).'/composer.json'],
]);

it('refuses every operation with the one fixed refusal while it is the Null sealer', function () {
    configure_kms(null, null, null);
    $sealer = app(SecretSealer::class);

    expect(fn () => $sealer->seal(new Secret('rk_test_probe'), sealer_binding()))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->open('anything', sealer_binding()))->toThrow(SealRefused::class)
        ->and(fn () => $sealer->rewrap('anything', sealer_binding()))->toThrow(SealRefused::class)
        ->and($sealer->needsRewrap('anything'))->toBeFalse()
        ->and($sealer->keyIdOf('anything'))->toBeNull()
        ->and($sealer->activeKeyId())->toBeNull()
        ->and($sealer->keyIds())->toBe([]);
});

it('boots and resolves with no configuration at all — the zero-credentials suite never needs the library', function () {
    configure_kms(null, null, null);

    expect(app(SecretSealer::class)->available())->toBeFalse();
    $this->get('/up')->assertOk();
});

it('binds the Null sealer when the library is there but the ring is not usable', function (?string $keys, ?string $active) {
    $library = require_crypto_core();
    Log::spy();
    configure_kms($library, $keys, $active);

    $sealer = app(SecretSealer::class);

    expect($sealer)->toBeInstanceOf(NullSecretSealer::class)
        ->and($sealer->available())->toBeFalse()
        ->and($sealer->unavailableReason())->toBe(SecretSealer::UNAVAILABLE_KEY_RING);
})->with([
    'no ring' => [null, null],
    'empty ring' => ['', 'k1'],
    'no active kid' => [key_ring_spec('k1'), null],
    'active kid not in the ring' => [key_ring_spec('k1'), 'k2'],
    'a key that is not base64' => ['k1:***not-base64***', 'k1'],
    'a key of the wrong length' => ['k1:'.base64_encode('short'), 'k1'],
    'an all-zero key' => ['k1:'.base64_encode(str_repeat("\0", 32)), 'k1'],
    'a bad kid' => ['K-1:'.'AAAA', 'K-1'],
    'the same key under two kids' => [key_ring_spec('k1').','.str_replace('k1:', 'k2:', key_ring_spec('k1')), 'k1'],
]);

it('binds the real sealer with the library and a valid ring', function () {
    configure_kms(require_crypto_core(), key_ring_spec('k1', 'k2'), 'k2');

    $sealer = app(SecretSealer::class);

    expect($sealer)->toBeInstanceOf(VentureKmsSecretSealer::class)
        ->and($sealer->available())->toBeTrue()
        ->and($sealer->unavailableReason())->toBeNull()
        ->and($sealer->activeKeyId())->toBe('k2')
        ->and($sealer->keyIds())->toBe(['k1', 'k2']);

    $sealed = $sealer->seal(new Secret('rk_test_roundtrip'), sealer_binding());
    expect($sealer->open($sealed, sealer_binding())->reveal())->toBe('rk_test_roundtrip');
});

it('logs an unusable ring once without any key material', function () {
    $library = require_crypto_core();
    Log::spy();
    SecretSealerFactory::forgetWarnings();
    $bad = 'k1:'.base64_encode('canary-key-material-too-short');
    configure_kms($library, $bad, 'k1');

    app(SecretSealer::class);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'kms')
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'canary')
        && ! str_contains($message, 'canary'))->atLeast()->once();
});

it('warns once, without any key material, when a ring is configured but the library cannot be had', function () {
    Log::spy();
    SecretSealerFactory::forgetWarnings();
    configure_kms('/nonexistent/libventure_crypto_core.so', key_ring_spec('k1'), 'k1');

    expect(app(SecretSealer::class))->toBeInstanceOf(NullSecretSealer::class);
    app()->forgetInstance(SecretSealer::class);
    app(SecretSealer::class);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'kms.library_unavailable_with_ring')
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR).$message, 'nonexistent')
        && ! str_contains(json_encode($context, JSON_THROW_ON_ERROR).$message, key_ring_spec('k1')))->once();
});

it('does not warn about a missing library when there is no ring either (the default state of every install)', function () {
    Log::spy();
    SecretSealerFactory::forgetWarnings();
    configure_kms(null, null, null);

    app(SecretSealer::class);

    Log::shouldNotHaveReceived('warning');
});

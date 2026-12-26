<?php

declare(strict_types=1);

/*
 * M7.8a (ADR 0014): the root key ring is configuration, and configuration only
 * ever comes from the environment of the box — empty in every file in the
 * repo, written by deploy/set-secret.sh alone (CLAUDE.md 4.13).
 */
it('reads the library, the ring and the active kid from the environment, in config/ventpay.php only', function () {
    $source = (string) file_get_contents(config_path('ventpay.php'));

    expect($source)->toContain("env('CRYPTO_CORE_LIBRARY')")
        ->and($source)->toContain("env('VENTPAY_KMS_KEYS')")
        ->and($source)->toContain("env('VENTPAY_KMS_ACTIVE_KID')")
        ->and(config('ventpay.kms'))->toHaveKeys(['library', 'keys', 'active_kid']);
});

it('has no default for the ring: a default would be a key in the repository', function () {
    expect((string) file_get_contents(config_path('ventpay.php')))
        ->not->toMatch("/env\\('VENTPAY_KMS_KEYS'\\s*,/")
        ->and((string) file_get_contents(config_path('ventpay.php')))->not->toMatch("/env\\('VENTPAY_KMS_ACTIVE_KID'\\s*,/");
});

it('lists the ring and the active kid, empty, in every environment example and in init-env.sh', function (string $file) {
    $text = (string) file_get_contents(base_path($file));

    expect($text)->toMatch('/^VENTPAY_KMS_KEYS=$/m')
        ->and($text)->toMatch('/^VENTPAY_KMS_ACTIVE_KID=$/m');
})->with(['.env.example', 'deploy/production.env.example', 'deploy/init-env.sh']);

it('names set-secret.sh as the only writer of the ring', function () {
    $script = (string) file_get_contents(base_path('deploy/set-secret.sh'));

    expect($script)->toContain('VENTPAY_KMS_KEYS')
        ->and($script)->toContain('VENTPAY_KMS_ACTIVE_KID')
        ->and($script)->toContain('--generate');
});

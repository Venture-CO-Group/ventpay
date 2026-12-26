<?php

declare(strict_types=1);

/*
 * M7.8a (ADR 0014): the crypto-core native library and the two private
 * Composer packages reach the images and the CI jobs only the pinned way — a
 * release tag and a SHA-256 committed in infra/crypto-core, a token that is a
 * BuildKit secret and never a layer, and a library that is fetched in the job
 * that must run the known-answer tests and absent in the job that proves the
 * suite needs no credential.
 *
 * Shape-of-the-files tests, on purpose: nothing here can build an image.
 */
function repo_file(string $path): string
{
    return (string) file_get_contents(base_path($path));
}

/** The text of one job of a workflow file. */
function workflow_job(string $workflow, string $job): string
{
    preg_match('/^  '.preg_quote($job, '/').":\n(.*?)(?=^  [a-z][a-z0-9-]*:\n|\z)/ms", repo_file(".github/workflows/{$workflow}"), $match);

    expect($match)->not->toBeEmpty("no job {$job} in {$workflow}");

    return $match[1];
}

it('pins the crypto-core release: a tag, a commit, and a checksum for every platform asset', function () {
    $sums = file(base_path('infra/crypto-core/SHA256SUMS'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $assets = [];
    foreach ($sums as $line) {
        expect($line)->toMatch('/^[0-9a-f]{64}  libventure_crypto_core-[a-z0-9_-]+\.(so|dylib)$/');
        $assets[] = explode('  ', $line)[1];
    }

    expect(trim(repo_file('infra/crypto-core/VERSION')))->toMatch('/^v\d+\.\d+\.\d+$/')
        ->and(trim(repo_file('infra/crypto-core/COMMIT')))->toMatch('/^[0-9a-f]{40}$/')
        ->and($assets)->toContain('libventure_crypto_core-linux-x86_64-gnu.so', 'libventure_crypto_core-linux-x86_64-musl.so', 'libventure_crypto_core-darwin-arm64.dylib');
});

it('the pinned library release is the one the Composer binding is locked to', function () {
    $lock = json_decode(repo_file('composer.lock'), true, flags: JSON_THROW_ON_ERROR);
    $versions = array_column($lock['packages'], 'version', 'name');

    expect($versions)->toHaveKey('venture/crypto-core')
        ->and($versions['venture/crypto-core'])->toBe(trim(repo_file('infra/crypto-core/VERSION')));
});

it('fetch.sh refuses an unpinned or mismatching download and never puts the token on a command line', function () {
    $script = repo_file('infra/crypto-core/fetch.sh');

    expect($script)->toContain('checksum mismatch')
        ->and($script)->toContain('is not pinned in SHA256SUMS')
        ->and($script)->toContain('-H @-')
        ->and($script)->not->toMatch('/-H\s+["\']?Authorization/');
});

it('the production image installs ffi, fetches the musl library by its pin, and the token is only ever a BuildKit secret', function () {
    $dockerfile = repo_file('Dockerfile');

    expect($dockerfile)->toMatch('/install-php-extensions[^\n]*\bffi\b/')
        ->and($dockerfile)->toContain('crypto-core/fetch.sh libventure_crypto_core-linux-x86_64-musl.so')
        ->and($dockerfile)->toContain('ENV CRYPTO_CORE_LIBRARY=')
        ->and($dockerfile)->toContain('type=secret,id=composer_auth')
        ->and($dockerfile)->not->toMatch('/^\s*(ARG|ENV)\s+COMPOSER_AUTH/m')
        ->and($dockerfile)->not->toMatch('/ghp_|github_pat_|gho_/');
});

it('the composer stage of the production image gets the private packages with the secret, and may skip the extension only there', function () {
    $dockerfile = repo_file('Dockerfile');

    preg_match('/FROM \$\{COMPOSER_IMAGE\} AS vendor\n(.*?)\nFROM /s', $dockerfile, $stage);

    expect($stage)->not->toBeEmpty()
        ->and($stage[1])->toContain('id=composer_auth')
        ->and($stage[1])->toContain('--ignore-platform-req=ext-ffi');
});

it('PHP in the production image allows FFI only in preloaded code, and preloads the binding and nothing else', function () {
    $ini = repo_file('docker/prod/php.ini');
    $preload = repo_file('docker/prod/preload.php');

    expect($ini)->toMatch('/^ffi\.enable\s*=\s*preload\s*$/m')
        ->and($ini)->toMatch('/^opcache\.preload\s*=\s*\/app\/docker\/prod\/preload\.php\s*$/m')
        ->and($preload)->toContain('vendor/venture/crypto-core/bindings/php/VentureCrypto.php')
        ->and(substr_count($preload, 'require_once'))->toBe(1);
});

it('the development image has ffi, and gets the library when it is built with the secret', function () {
    $dockerfile = repo_file('docker/php/Dockerfile');

    expect($dockerfile)->toMatch('/\bffi\b/')
        ->and($dockerfile)->toContain('fetch.sh libventure_crypto_core-linux-x86_64-musl.so')
        ->and($dockerfile)->toContain('required=false')
        ->and(repo_file('docker/php/ventpay.ini'))->toMatch('/^ffi\.enable\s*=\s*preload\s*$/m');
});

it('the CI quality job runs the known-answer tests on Linux: ffi, the pinned gnu library, and a failing (not skipping) guard', function () {
    $job = workflow_job('ci.yml', 'quality');

    expect($job)->toMatch('/extensions:[^\n]*\bffi\b/')
        ->and($job)->toContain('infra/crypto-core/fetch.sh libventure_crypto_core-linux-x86_64-gnu.so')
        ->and($job)->toContain('CRYPTO_CORE_LIBRARY:')
        ->and($job)->toContain('VENTPAY_REQUIRE_CRYPTO_CORE')
        ->and($job)->toContain('secrets.VENTURE_PACKAGES_TOKEN');
});

it('the zero-credentials job proves the Null path: it has no library and never asks for one', function () {
    $job = workflow_job('ci.yml', 'no-secrets-required');

    expect($job)->not->toContain('CRYPTO_CORE_LIBRARY')
        ->and($job)->not->toContain('VENTPAY_REQUIRE_CRYPTO_CORE')
        ->and($job)->not->toContain('fetch.sh');
});

it('every CI step that runs composer install carries the package token, from the secret and in that step only', function () {
    $ci = repo_file('.github/workflows/ci.yml');

    // The token is not a workflow-wide or job-wide variable: only the install step sees it.
    expect($ci)->not->toMatch('/^env:\n(?:  .*\n)*?  COMPOSER_AUTH:/m');

    // A step runs to the next list item at the same indent.
    preg_match_all('/      - name: Composer install\n((?:(?!      - ).*\n)*)/', $ci, $steps);
    expect(count($steps[1]))->toBeGreaterThanOrEqual(6);

    foreach ($steps[1] as $step) {
        expect($step)->toContain('composer install');
        expect($step)->toContain('COMPOSER_AUTH:')->and($step)->toContain('secrets.VENTURE_PACKAGES_TOKEN');
    }
});

it('the images CI builds are given the composer_auth secret', function () {
    expect(workflow_job('ci.yml', 'prod-image'))->toContain('composer_auth=')
        ->and(workflow_job('ci.yml', 'image'))->toContain('composer_auth=')
        ->and(workflow_job('release.yml', 'image'))->toContain('composer_auth=')
        ->and(workflow_job('release.yml', 'image'))->toContain('secrets.VENTURE_PACKAGES_TOKEN');
});

it('a release tag cannot be built while a dev pin is in composer.json or composer.lock', function () {
    $release = workflow_job('release.yml', 'image');

    expect($release)->toContain('php scripts/release-pins.php')
        ->and($release)->toContain("startsWith(github.ref, 'refs/tags/v')")
        // before the image is built and pushed
        ->and(strpos($release, 'release-pins.php'))->toBeLessThan((int) strpos($release, 'docker/build-push-action'));
});

it('release-pins.php fails on a dev pin and passes on released versions', function (array $require, array $locked, bool $passes) {
    $dir = sys_get_temp_dir().'/ventpay-pins-'.bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir.'/composer.json', json_encode(['require' => $require]));
    file_put_contents($dir.'/composer.lock', json_encode(['packages' => $locked, 'packages-dev' => []]));

    try {
        exec('php '.escapeshellarg(base_path('scripts/release-pins.php')).' '.escapeshellarg($dir).' 2>&1', $output, $code);
    } finally {
        unlink($dir.'/composer.json');
        unlink($dir.'/composer.lock');
        rmdir($dir);
    }

    expect($code === 0)->toBe($passes);
    if (! $passes) {
        expect(implode("\n", $output))->toContain('venture/kms');
    }
})->with([
    'released' => [['php' => '^8.3', 'venture/kms' => '^0.3.0'], [['name' => 'venture/kms', 'version' => 'v0.3.0']], true],
    'dev branch with a commit' => [['venture/kms' => 'dev-feat/sealed-secret-v2-php#1393ab6f326d3cd6e843dbf46d3ae164ec87406b'], [['name' => 'venture/kms', 'version' => 'v0.3.0']], false],
    'dev-master' => [['venture/kms' => 'dev-master'], [['name' => 'venture/kms', 'version' => 'v0.3.0']], false],
    'at-dev flag' => [['venture/kms' => '^0.3@dev'], [['name' => 'venture/kms', 'version' => 'v0.3.0']], false],
    'a -dev suffix' => [['venture/kms' => '0.3.x-dev'], [['name' => 'venture/kms', 'version' => 'v0.3.0']], false],
    'released in json, dev in the lock' => [['venture/kms' => '^0.3.0'], [['name' => 'venture/kms', 'version' => 'dev-feat/sealed-secret-v2-php']], false],
]);

it('the dev pin that is in composer.json today is marked with a TODO that names the switch', function () {
    $composer = json_decode(repo_file('composer.json'), true, flags: JSON_THROW_ON_ERROR);
    $constraint = $composer['require']['venture/kms'];

    // Either the pin is already released (the owner switched it), or it is the known dev pin AND says why.
    if (str_starts_with($constraint, 'dev-')) {
        expect($constraint)->toMatch('/^dev-feat\/sealed-secret-v2-php#[0-9a-f]{40}$/')
            ->and($composer['extra']['ventpay-todo-kms-pin'] ?? '')->toContain('^0.3.0');
    } else {
        expect($constraint)->toMatch('/^\^0\.3\.\d+$/')
            ->and($composer['extra'] ?? [])->not->toHaveKey('ventpay-todo-kms-pin');
    }
});

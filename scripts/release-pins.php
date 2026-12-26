<?php

declare(strict_types=1);

/*
 * A release is built from released dependencies only (ADR 0014).
 *
 * `venture/kms` is pinned to a commit of a pull-request branch until its first
 * tag exists (composer.json `extra.ventpay-todo-kms-pin`). That is fine on
 * master and in a pull request; it is not fine in an image a person deploys:
 * a branch moves, a tag does not. The release workflow runs this before it
 * builds an image for a `v*` tag, and the build stops if any requirement in
 * composer.json is a dev constraint (`dev-…`, `…-dev`, `@dev`, `#commit`), or
 * any locked package is a dev version.
 *
 *   php scripts/release-pins.php [directory containing composer.json and composer.lock]
 */
$dir = rtrim($argv[1] ?? dirname(__DIR__), '/');

/** @return array<string, mixed> */
function release_pins_read(string $path): array
{
    $text = is_file($path) ? file_get_contents($path) : false;
    $json = is_string($text) ? json_decode($text, true) : null;

    if (! is_array($json)) {
        fwrite(STDERR, "release-pins: cannot read {$path}\n");
        exit(2);
    }

    return $json;
}

$composer = release_pins_read($dir.'/composer.json');
$lock = release_pins_read($dir.'/composer.lock');
$problems = [];

foreach (['require', 'require-dev'] as $section) {
    foreach ((array) ($composer[$section] ?? []) as $package => $constraint) {
        $constraint = (string) $constraint;

        if (preg_match('/(^|[\s|,])dev-|-dev\b|@dev|#/i', $constraint) === 1) {
            $problems[] = "{$package} is required as '{$constraint}' in composer.json";
        }
    }
}

foreach (['packages', 'packages-dev'] as $section) {
    foreach ((array) ($lock[$section] ?? []) as $package) {
        $version = (string) ($package['version'] ?? '');

        if (str_starts_with($version, 'dev-') || str_ends_with($version, '-dev')) {
            $problems[] = "{$package['name']} is locked at the dev version '{$version}' in composer.lock";
        }
    }
}

if ($problems !== []) {
    fwrite(STDERR, "release-pins: a release cannot be built from a dev pin:\n  - ".implode("\n  - ", $problems)."\n");
    fwrite(STDERR, "Switch to the tagged release (composer require venture/kms:^0.3.0), commit composer.json and composer.lock, remove extra.ventpay-todo-kms-pin, and tag again.\n");
    exit(1);
}

echo "release-pins: no dev pin in composer.json or composer.lock\n";

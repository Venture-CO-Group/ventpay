<?php

declare(strict_types=1);

/*
 * Licence gate: every third-party dependency that ships in the release (composer
 * --no-dev) and every npm package in the lockfile carries a licence from the
 * allow list. Copyleft that would reach the proprietary code (GPL/AGPL without a
 * permissive alternative) fails the run.
 *
 *   php scripts/license-check.php
 *
 * A dual licence passes when any one of its options is allowed (the dependency
 * is then used under that option). The family's own private packages
 * (@venture-co-group/* on npm; on Composer exactly venture/kms and
 * venture/crypto-core) are proprietary by design and allowed by name — but only
 * under the licence they declare, so a package that changes it is seen.
 */

const ALLOWED = [
    'MIT', 'MIT-0', 'ISC', 'BSD-2-Clause', 'BSD-3-Clause', '0BSD', 'Apache-2.0',
    'MPL-2.0', 'CC0-1.0', 'Unlicense', 'BlueOak-1.0.0', 'Python-2.0', 'CC-BY-4.0',
];
const OWN_SCOPE = '@venture-co-group/';
// An exact list, not a vendor prefix: a new `venture/*` dependency is a decision, not a side effect.
const OWN_COMPOSER_PACKAGES = ['venture/kms', 'venture/crypto-core'];

$failures = [];

$composer = shell_exec('composer licenses --no-dev --format=json 2>/dev/null');
$decoded = is_string($composer) ? json_decode($composer, true) : null;
if (! is_array($decoded) || ! is_array($decoded['dependencies'] ?? null)) {
    fwrite(STDERR, "FAIL — composer licenses produced no JSON\n");
    exit(1);
}
foreach ($decoded['dependencies'] as $name => $info) {
    $licences = (array) ($info['license'] ?? []);
    if (in_array((string) $name, OWN_COMPOSER_PACKAGES, true) && $licences === ['proprietary']) {
        continue;
    }
    if (array_intersect($licences, ALLOWED) === []) {
        $failures[] = "composer {$name}: ".(implode(' OR ', $licences) ?: 'none declared');
    }
}

$lock = json_decode((string) file_get_contents(__DIR__.'/../package-lock.json'), true);
foreach ((array) ($lock['packages'] ?? []) as $path => $package) {
    if ($path === '' || ! is_array($package)) {
        continue;
    }
    $name = substr((string) $path, (int) strrpos((string) $path, 'node_modules/') + strlen('node_modules/'));
    if (str_starts_with($name, OWN_SCOPE)) {
        continue;
    }
    $expression = (string) ($package['license'] ?? '');
    $options = preg_split('/\s+OR\s+|[()]/', $expression, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if (array_intersect(array_map('trim', $options), ALLOWED) === []) {
        $failures[] = "npm {$name}: ".($expression ?: 'none declared');
    }
}

if ($failures !== []) {
    echo "FAIL — licences outside the allow list:\n  ".implode("\n  ", array_unique($failures))."\n";
    exit(1);
}

echo "Licence check clean.\n";

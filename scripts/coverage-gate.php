<?php

declare(strict_types=1);

/**
 * Per-module coverage thresholds.
 *
 * Pest's --min is one number for the whole suite, and CLAUDE.md chapter 8 asks
 * for more than one: 85 percent everywhere, 95 in the modules that compute
 * money. A single global number lets a well-covered kernel carry an untested
 * billing path.
 *
 * Reads the clover report Pest writes, counts covered lines per module, and
 * fails loudly. A module with no code yet is skipped — not silently passed:
 * the run prints what it measured.
 */
const THRESHOLDS = [
    'Ledger' => 95.0,
    'Payments' => 95.0,
    'Tax' => 95.0,
    'Invoicing' => 95.0,
    'Metering' => 95.0,
];

$report = $argv[1] ?? 'coverage.xml';

if (! is_file($report)) {
    fwrite(STDERR, "No coverage report at {$report}.\n");

    exit(1);
}

$xml = simplexml_load_file($report);

if ($xml === false) {
    fwrite(STDERR, "Cannot parse {$report}.\n");

    exit(1);
}

/** @var array<string, array{covered: int, total: int}> $modules */
$modules = [];

foreach ($xml->xpath('//file') ?: [] as $file) {
    $path = (string) $file['name'];

    if (preg_match('#/app/Modules/([A-Za-z]+)/#', $path, $matches) !== 1) {
        continue;
    }

    $module = $matches[1];
    $modules[$module] ??= ['covered' => 0, 'total' => 0];

    foreach ($file->line as $line) {
        if ((string) $line['type'] !== 'stmt') {
            continue;
        }

        $modules[$module]['total']++;

        if ((int) $line['count'] > 0) {
            $modules[$module]['covered']++;
        }
    }
}

$failed = false;

foreach (THRESHOLDS as $module => $threshold) {
    $counts = $modules[$module] ?? ['covered' => 0, 'total' => 0];

    if ($counts['total'] === 0) {
        printf("  %-12s no code yet\n", $module);

        continue;
    }

    $percentage = $counts['covered'] / $counts['total'] * 100;
    $ok = $percentage >= $threshold;
    $failed = $failed || ! $ok;

    printf(
        "  %-12s %6.2f%% of %d lines (needs %.0f%%) %s\n",
        $module,
        $percentage,
        $counts['total'],
        $threshold,
        $ok ? 'ok' : 'FAIL'
    );
}

if ($failed) {
    fwrite(STDERR, "\nA money-handling module is below its coverage threshold.\n");

    exit(1);
}

echo "Per-module coverage thresholds met.\n";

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

    // No leading slash required: a relative `name` attribute — another
    // working directory, a container path rewrite, a different clover writer
    // — would otherwise match nothing, and every module would read as
    // "no code yet".
    if (preg_match('#(?:^|/)app/Modules/([A-Za-z]+)/#', $path, $matches) !== 1) {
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

if ($modules === []) {
    // The difference between "everything is covered" and "nothing was
    // measured" has to be loud, because only one of them is good news.
    fwrite(STDERR, "The coverage report contains no app/Modules files at all — nothing was measured.\n");

    exit(1);
}

$failed = false;

foreach (THRESHOLDS as $module => $threshold) {
    $counts = $modules[$module] ?? ['covered' => 0, 'total' => 0];

    if ($counts['total'] === 0) {
        // "No code yet" is only acceptable when there is genuinely no code.
        // A renamed directory, a narrowed <source>, or a stray
        // @codeCoverageIgnore would otherwise turn this gate green.
        $directory = dirname(__DIR__).'/app/Modules/'.$module;
        // Not glob with GLOB_BRACE: that constant does not exist on musl
        // (Alpine), where the script would die with an undefined-constant
        // error instead of its own message — and the brace pattern misses
        // anything deeper than four levels anyway.
        $files = 0;

        if (is_dir($directory)) {
            $tree = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

            foreach ($tree as $entry) {
                if ($entry instanceof SplFileInfo && $entry->getExtension() === 'php') {
                    $files++;
                }
            }
        }

        if ($files > 0) {
            printf("  %-12s %d file(s) on disk, nothing measured  FAIL\n", $module, $files);
            $failed = true;

            continue;
        }

        printf("  %-12s no code yet\n", $module);

        continue;
    }

    $percentage = $counts['covered'] / $counts['total'] * 100;
    // Floored for display: 94.996 printed as "95.00%% ... FAIL" is a
    // confusing thing to read in a red build.
    $shown = floor($percentage * 100) / 100;
    $ok = $percentage >= $threshold;
    $failed = $failed || ! $ok;

    printf(
        "  %-12s %6.2f%% of %d lines (needs %.0f%%) %s\n",
        $module,
        $shown,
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

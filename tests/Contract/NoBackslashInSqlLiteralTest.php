<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A backslash right before a closing quote inside raw SQL — `escape '\'` —
 * reads as an escaped quote to PDO's placeholder parser on PHP 8.3 (what CI and
 * production run): the literal never closes, the `?` placeholders after it
 * are miscounted, and the query fails on the client before Postgres sees it.
 * PHP 8.4 gave pdo_pgsql its own parser, which reads it right — so a machine
 * on 8.4+ passes every test and production returns 500 (UI v2 search and list
 * filters, 2026-10-16). Postgres' LIKE escape is already `\` by default; the
 * clause is never needed.
 */
it('a nyers SQL-ben nincs záró idézőjel előtti backslash (PHP 8.3 PDO-parser)', function () {
    $hits = [];

    foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
        foreach (explode("\n", $file->getContents()) as $number => $line) {
            if (preg_match("/escape\\s*'\\\\\\\\*'/i", $line) === 1) {
                $hits[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    expect($hits)->toBe([]);
});

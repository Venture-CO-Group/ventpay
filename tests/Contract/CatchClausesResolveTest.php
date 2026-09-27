<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Every `catch` names a class that exists.
 *
 * In a namespaced file, `catch (Throwable $e)` without `use Throwable;`
 * catches `App\…\Throwable` — a class that does not exist — and PHP lets the
 * exception straight through without a word. A retry that was meant to give
 * back its claim on a provider failure did exactly that (PR #70): the payment
 * stayed claimed, nothing could retry it, and no test noticed until one threw.
 */
it('minden catch-típus létező osztályra oldódik fel', function () {
    $offenders = [];

    foreach ((new Finder)->files()->in(base_path('app'))->name('*.php') as $file) {
        // Code only: a `catch (Throwable)` inside a comment is prose.
        $source = implode('', array_map(
            fn ($token): string => is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $token[1]) : $token,
            token_get_all($file->getContents()),
        ));

        if (preg_match('/^namespace\s+([^;]+);/m', $source, $ns) !== 1) {
            continue;
        }

        preg_match_all('/^use\s+([^;{]+?)(?:\s+as\s+(\w+))?;/m', $source, $uses, PREG_SET_ORDER);
        $imports = [];

        foreach ($uses as $use) {
            $fqcn = trim($use[1]);
            $imports[$use[2] ?? substr(strrchr('\\'.$fqcn, '\\'), 1)] = $fqcn;
        }

        preg_match_all('/catch\s*\(([^)$]+)\$?\w*\)/', $source, $catches);

        foreach ($catches[1] as $types) {
            foreach (array_map('trim', explode('|', $types)) as $type) {
                if ($type === '') {
                    continue;
                }

                $resolved = str_starts_with($type, '\\')
                    ? ltrim($type, '\\')
                    : ($imports[explode('\\', $type)[0]] ?? $ns[1].'\\'.$type);

                if (! class_exists($resolved) && ! interface_exists($resolved)) {
                    $offenders[] = $file->getRelativePathname().": catch ({$type}) → {$resolved}";
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});

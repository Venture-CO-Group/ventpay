<?php

declare(strict_types=1);

/**
 * Az admin felület egyetlen színt, spacinget és fontot sem mond ki magától.
 *
 * A `CLAUDE.md` 11. pontja és a `.claude/rules/frontend-tokens.md` ugyanazt
 * mondja: minden érték a `@venture-co-group/design` tokenekből jön. Ez a teszt
 * az, ami ezt betartatja — enélkül a szabály jószándék, és az első sürgős
 * képernyőn el is fogy.
 *
 * *Amelyik pillanatban egy képernyő birtokol egy színt, a design system
 * megszűnik design system lenni, és javaslattá válik.* Nem azért, mert az az
 * egy szín rossz — hanem mert onnantól két igazságforrás van ugyanarra, és a
 * következő téma-váltás az egyiket otthagyja.
 *
 * Amit NEM tilt: a `0`-t, az `1fr`-t, a `100vh`-t, a százalékot és a
 * `minmax()` arányait. Ezek elrendezési arányok, nem dizájn-döntések — egy
 * rácsban a „maradék hely" nem token kérdése.
 */
$styleBlocks = function (string $file): array {
    $source = (string) file_get_contents($file);

    preg_match_all('/<style[^>]*>(.*?)<\/style>/s', $source, $matches);

    return $matches[1];
};

$vueFiles = function (): array {
    $files = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('resources/js/admin'))
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'vue') {
            $files[] = $file->getPathname();
        }
    }

    return $files;
};

it('SEMMILYEN szín nincs beégetve az admin képernyőkbe', function () use ($vueFiles, $styleBlocks) {
    $offences = [];

    foreach ($vueFiles() as $file) {
        foreach ($styleBlocks($file) as $css) {
            // Hexa, rgb(), hsl(), oklch() és a named színek közül az, amit
            // tényleg le szoktak írni. A `transparent` és a `currentColor`
            // nem szín-döntés: az egyik a hiányát mondja, a másik az
            // öröklést.
            preg_match_all(
                '/#[0-9a-fA-F]{3,8}\b|\b(?:rgba?|hsla?|oklch|oklab|color-mix)\s*\(|'
                .'\b(?:white|black|red|green|blue|gray|grey|silver|navy|teal|olive|maroon)\b/',
                $css,
                $found,
            );

            foreach ($found[0] as $hit) {
                $offences[] = basename($file).': '.$hit;
            }
        }
    }

    expect($offences)->toBe([], "Beégetett szín az admin felületen:\n".implode("\n", $offences));
});

it('SEMMILYEN spacing vagy méret nincs beégetve', function () use ($vueFiles, $styleBlocks) {
    $offences = [];

    foreach ($vueFiles() as $file) {
        foreach ($styleBlocks($file) as $css) {
            // A médiakérdések küszöbe kivétel: egy töréspont nem dizájn-token,
            // hanem az a szélesség, ahol EZ az elrendezés megszűnik működni,
            // és a design system nem ismerheti minden képernyő rácsát.
            $withoutQueries = (string) preg_replace('/@media[^{]*\{/', '', $css);

            preg_match_all('/(?<![\w-])-?\d*\.?\d+(px|rem|em|ch|pt|cm|mm|in)\b/', $withoutQueries, $found);

            foreach ($found[0] as $hit) {
                $offences[] = basename($file).': '.$hit;
            }
        }
    }

    expect($offences)->toBe([], "Beégetett méret az admin felületen:\n".implode("\n", $offences));
});

it('SEMMILYEN betűcsalád nincs beégetve', function () use ($vueFiles, $styleBlocks) {
    $offences = [];

    foreach ($vueFiles() as $file) {
        foreach ($styleBlocks($file) as $css) {
            preg_match_all('/font-family\s*:\s*([^;]+);/', $css, $found);

            foreach ($found[1] as $value) {
                if (! str_contains($value, 'var(--vt-font')) {
                    $offences[] = basename($file).': font-family: '.trim($value);
                }
            }
        }
    }

    expect($offences)->toBe([], "Beégetett betűcsalád:\n".implode("\n", $offences));
});

it('a képernyők LÉTEZŐ tokenekre hivatkoznak, nem kitaláltakra', function () use ($vueFiles, $styleBlocks) {
    // A másik fele, és ez fogta meg az első alakomat: a tokeneket kitalálni
    // pont olyan könnyű, mint beégetni egy színt — csak épp nem bukik el
    // semmin. A `var(--vt-color-surface-base)` szabályos CSS, átmegy minden
    // lint-en, és egy STÍLUSTALAN felületet ad, mert ilyen token nincs.
    $tokens = (string) file_get_contents(
        base_path('node_modules/@venture-co-group/design/dist/tokens.css')
    );

    preg_match_all('/--vt-[a-z0-9-]+/', $tokens, $declared);
    $known = array_flip($declared[0]);

    $offences = [];

    foreach ($vueFiles() as $file) {
        foreach ($styleBlocks($file) as $css) {
            preg_match_all('/var\(\s*(--vt-[a-z0-9-]+)/', $css, $used);

            foreach ($used[1] as $token) {
                if (! isset($known[$token])) {
                    $offences[] = basename($file).': '.$token;
                }
            }
        }
    }

    expect($offences)->toBe([], "Nem létező design token:\n".implode("\n", $offences));
});

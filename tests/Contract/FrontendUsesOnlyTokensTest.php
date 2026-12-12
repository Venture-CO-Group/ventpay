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

/**
 * A csomag deklarált tokenjei, a repóban tartott másolatból.
 *
 * @return list<string>
 */
function declared_tokens(): array
{
    $lines = file(base_path('tests/Fixtures/design-tokens.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    return array_values(array_filter(
        $lines === false ? [] : $lines,
        fn (string $line): bool => ! str_starts_with($line, '#'),
    ));
}

/**
 * Amit a sablonból ténylegesen mérni kell.
 *
 * KIVONÁSSAL, NEM ILLESZTÉSSEL, és ennek a különbségnek ára volt. Az első
 * alakom mindent nézett a `<style>` blokkokon kívül, és ráfutott a saját
 * kommentemre, ami azt magyarázza, MIÉRT nem szabad `:style`-t írni — egy őr,
 * ami a róla szóló mondatot is szabálysértésnek veszi, zaj.
 *
 * A javításom viszont `<template[^>]*>(.*?)<\/template>`-re szűkített, és a
 * nem mohó illesztés az ELSŐ `</template>`-nél megáll. A `Subscriptions.vue`
 * sablonjában van egy beágyazott `<template v-else>` — tehát az utolsó
 * százhetven karaktere vizsgálatlan maradt, és egy oda ültetett
 * `style="color:#ff0000"` észrevétlen ment volna át. A szűkítés nem csak a
 * kommentet vette ki a képből: lyukat is ütött, méghozzá pont ott, ahol a
 * sablonok a legösszetettebbek.
 *
 * Ezért most a három ZAJFORRÁST vonjuk ki — HTML komment, `<script>`,
 * `<style>` —, és ami marad, az MIND sablon.
 *
 * EGY MENETBEN, és ez a harmadik alak. A második kivonásos alakom sorrendet
 * cserélt — előbb a kommentet —, és a re-review megmutatta, hogy a lyuk csak
 * átköltözött: egy `<script>`-ben idézett `<!--` párba állt a sablon első
 * valódi `-->`-jával, és a köztük lévő sablon kiesett. Egymás utáni
 * cserékkel MINDEN sorrendnek van ilyen esete, mert mindegyik menet a
 * korábbiak maradékán dolgozik.
 *
 * Egyetlen alternáció viszont úgy dolgozik, mint egy tokenizáló: balról
 * jobbra halad, és mindig a LEGKORÁBBAN KEZDŐDŐ szerkezet nyer. Egy scriptben
 * álló `<!--` így a script része, egy kommentben álló `<style>` a kommenté —
 * egyik sem nyithat semmit.
 */
function scannable_template(string $source): string
{
    return (string) preg_replace(
        '/<!--.*?-->|<script\b[^>]*>.*?<\/script>|<style\b[^>]*>.*?<\/style>/s',
        '',
        $source,
    );
}

$vueFiles = function (): array {
    $files = [];

    // V5a: the hosted onboarding page (/m/onboarding) is held to the same rule.
    foreach (['resources/js/admin', 'resources/js/onboarding'] as $root) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root)));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'vue') {
                $files[] = $file->getPathname();
            }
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
    // A FIXTÚRÁBÓL, nem a `node_modules`-ból. A CI-ban nincs `npm ci` — a
    // privát csomagokhoz `NPM_TOKEN` kell (#56) —, és ott a telepített
    // csomagot olvasva ez a teszt elhasalna. Kihagyni viszont a legrosszabb
    // volna: pont az a garancia tűnne el csendben, ami miatt megírtuk.
    //
    // Hogy a fixtúra még IGAZ-e, azt a következő teszt méri, ott, ahol a
    // csomag tényleg telepítve van.
    $known = array_flip(declared_tokens());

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

it('a token-fixtúra még EGYEZIK a telepített csomaggal', function () {
    // A másik fele, és ez az, ami miatt a fixtúra nem válik hazuggá. Ott fut
    // le, ahol a csomag telepítve van — fejlesztői gépen mindig, a CI-ban
    // attól a naptól, hogy az `NPM_TOKEN` megvan.
    //
    // Nem „kihagyva, mert kényelmes": kihagyva ott, ahol nincs mihez mérni,
    // és HANGOSAN mérve mindenhol máshol.
    $installed = base_path('node_modules/@venture-co-group/design/dist/tokens.css');

    if (! is_file($installed)) {
        test()->markTestSkipped(
            'A @venture-co-group/design nincs telepítve — a fixtúra elcsúszása itt nem mérhető.'
        );
    }

    preg_match_all('/--vt-[a-z0-9-]+/', (string) file_get_contents($installed), $found);

    $actual = array_values(array_unique($found[0]));
    sort($actual);

    $fixture = declared_tokens();
    sort($fixture);

    expect($fixture)->toBe(
        $actual,
        'A design tokenek listája elmozdult a fixtúra alatt. Frissítsd a '
        .'tests/Fixtures/design-tokens.txt-t a telepített csomagból — és nézd meg, '
        .'mi tűnt el, mielőtt megteszed: egy ELTŰNT token minden képernyőt érint, '
        .'ami hivatkozik rá.'
    );
});

it('a SABLONBAN sincs beégetett stílus — se inline, se kötésben', function () use ($vueFiles) {
    // A rés, amit a második reviewer mért meg: a fenti három teszt CSAK a
    // `<style>` blokkokat nézte. Átment rajta az `style="color:#ff0000"`, a
    // `:style="{ color: … }"` kötés, és a felsorolásomon kívüli nevesített
    // színek is.
    //
    // A jelenlegi öt képernyő tiszta — de a másik tíz most jön, és egy rés,
    // amiről tudunk, a következő sürgős képernyőn fog kinyílni. *Egy szabály,
    // amit a sablon meg tud kerülni, a sablonban fog elfogyni.*
    $offences = [];

    foreach ($vueFiles() as $file) {
        $source = (string) file_get_contents($file);

        $template = scannable_template($source);

        // Bármilyen `style` attribútum, statikus vagy kötött. Nincs
        // „elfogadható" alakja: ami stílus, az tokenből jön, és ami tokenből
        // jön, az egy osztályban van.
        if (preg_match_all('/(?<![\w-])(?::|v-bind:)?style\s*=/', $template, $found) > 0) {
            foreach ($found[0] as $hit) {
                $offences[] = basename($file).': '.trim($hit);
            }
        }
    }

    expect($offences)->toBe(
        [],
        "Inline stílus a sablonban — tokenből jöjjön, osztályon át:\n".implode("\n", $offences)
    );
});

it('a teszt MÉR is: egy ültetett inline stílus megbukna rajta', function () use ($vueFiles) {
    // Enélkül az előző állítás vákuumban igaz volna — öt fájl, amiben
    // véletlenül nincs `style=`. A minta itt fut le azon, amit tilt.
    $pattern = '/(?<![\w-])(?::|v-bind:)?style\s*=/';

    $planted = '<template><div style="color:#ff0000">x</div></template>';

    expect(preg_match($pattern, scannable_template($planted)))->toBe(1);

    $bound = '<template><div :style="{ color: accent }">x</div></template>';

    expect(preg_match($pattern, scannable_template($bound)))->toBe(1);

    // A BEÁGYAZOTT SABLON UTÁN, és ez az eset bukott el némán a szűkített
    // alakban: a nem mohó illesztés a belső `</template>`-nél megállt, tehát
    // ez a sor a mérésen kívül esett. A `Subscriptions.vue` pont így épül fel.
    $afterNested = '<template><div><template v-else>a</template></div>'
        .'<p style="color:#ff0000">x</p></template>';

    expect(preg_match($pattern, scannable_template($afterNested)))->toBe(1);

    // És a másik irány: amit KI kell vonni, az tényleg kimarad. A saját
    // magyarázó kommentem és a `<script>` blokk doksija nem szabálysértés.
    $explained = "<script setup>\n/** Soha ne írj :style=\"…\" kötést. */\n</script>"
        ."\n<template><!-- és itt sem: style=\"…\" --><div class=\"x\">x</div></template>";

    expect(preg_match($pattern, scannable_template($explained)))->toBe(0);

    // Egy kommentben idézett `<style>` nyitótag NEM nyelheti le a sablon
    // maradékát. A régi sorrendben ez a kommentből induló „blokk" a valódi
    // `</style>`-ig tartott, és az ültetett inline stílus eltűnt a mérésből.
    $quotedTag = '<template><!-- a <style> blokkban tilos --><p style="color:#f00">x</p></template>'
        .'<style scoped>.a{}</style>';

    expect(preg_match($pattern, scannable_template($quotedTag)))->toBe(1);

    // És a fordítottja, ami a sorrendcsere után nyílt ki: a scriptben idézett
    // `<!--` nem nyithat kommentet a sablon első `-->`-jáig.
    $quotedOpener = "<script setup>\nconst m = '<!--'\n</script>"
        .'<template><div><p style="color:#f00">x</p><!-- ok --></div></template>';

    expect(preg_match($pattern, scannable_template($quotedOpener)))->toBe(1);

    // És van mit mérnie: a képernyők tényleg léteznek.
    expect(count($vueFiles()))->toBeGreaterThan(0);
});

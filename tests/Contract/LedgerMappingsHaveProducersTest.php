<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

/**
 * Minden könyvelési leképzéshez tartozik valódi kibocsátó — vagy egy kimondott,
 * emberi kapura hivatkozó halasztás.
 *
 * Ez a teszt egy konkrét hibából született. Az M4.4 review-ja azt jelentette,
 * hogy a token-események neve nem egyezik a leképzés kulcsaival, és a javítás
 * „átnevezve" címszóval ment ki — miközben a leképzés kulcsai (`tokens.consumed`)
 * SOHA nem is egyeztek volna, mert ilyen nevű eseményt a kódbázisban senki nem
 * bocsát ki. A hiba JELE a NULLA: egy meg nem érkező esemény nem dob kivételt,
 * a mérleg egyensúlyban marad, és a 2300-as kötelezettségen örökre ott ül a
 * token-egyenleg.
 *
 * Az aranyminták nem fogják meg: azok KÉZZEL gyártott eseményeket etetnek a
 * mapperbe, tehát pontosan olyan bemenetet, amit a valódi út soha nem állít elő.
 * Zöldek, és egy nem létező lánc helyességét bizonyítják.
 *
 * A halasztás maga lehet helyes döntés — kitalált értéken könyvelni rosszabb
 * volna. Amit ez a teszt megkövetel, az annyi, hogy a halasztás LE LEGYEN ÍRVA,
 * és egy emberi kapu hordozza.
 *
 * @var array<string, string>
 */
const AWAITING_PRODUCER = [

    // A `billing_document.credited` 2026-09-20-án lekerült erről a listáról:
    // a kibocsátója megépült (`DatabaseBillingDocuments::credit()`), a
    // tulajdonos #55-ös döntése szerint, a kapcsoló mögött. A második teszt
    // lentebb azt is megköveteli, hogy ne kerüljön vissza némán.

    // `psp_fee.observed` és `dispute.fee_charged` HUMAN-QUEUE #96 (c)-vel
    // lekerült erről a listáról: mindkettő a Stripe kibontott balance
    // transaction sorát olvassa be, a fizetés, illetve a vita
    // visszakérdezésén keresztül (`DatabasePayments::recordSettlement()`,
    // `::recordDisputeFee()`), soha nem a webhook payloadból.
];

/**
 * Az `app/` alatt kibocsátott esemény-nevek.
 *
 * A szó szerinti `new OutboxEvent('név')` alakot, ÉS egy egyszerű
 * `ClassName::CONST` első argumentumot lát — ez utóbbit a hívó fájl saját
 * `use`-importján és egy `ReflectionClass`-on át oldja fel (PR #91 review NIT:
 * `FeeEvent::PSP_FEE_OBSERVED` innentől determinisztikus id-t visz, épp azért,
 * mert az esemény NEVE és az id-sémája egy helyen, egy osztályban lakik —
 * ennek a tesztnek pedig ismernie kell, különben pont az teszi láthatatlanná
 * a kibocsátót, amit ő maga követel meg). Bármi ennél számítottabb — string
 * összefűzés, változó — láthatatlan marad. A hibairány biztonságos marad: a
 * leképzés árvának látszik, és a teszt HANGOSAN bukik, nem csendben átenged.
 * A két dinamikus kibocsátó (`DatabaseSubscriptions::eventNameFor()`,
 * `DatabaseDunningProcesses`) `subscription.*` és `dunning.*` neveket ad,
 * amikre ma egyetlen leképzés sem kulcsol — ha valaha fog, a nevét ide vagy a
 * halasztási listára kell írni.
 *
 * @return list<string>
 */
function produced_event_names(): array
{
    $names = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        preg_match_all(
            "/new OutboxEvent\(\s*'([a-z0-9_.]+)'/",
            $contents,
            $matches,
        );

        foreach ($matches[1] as $name) {
            $names[] = $name;
        }

        preg_match_all(
            '/new OutboxEvent\(\s*([A-Za-z_][A-Za-z0-9_]*)::([A-Z0-9_]+)/',
            $contents,
            $constantMatches,
            PREG_SET_ORDER,
        );

        foreach ($constantMatches as $match) {
            $resolved = resolve_producer_class_constant($contents, $match[1], $match[2]);

            if ($resolved !== null) {
                $names[] = $resolved;
            }
        }
    }

    return array_values(array_unique($names));
}

/**
 * Resolves a `ShortName::CONST` seen as `new OutboxEvent(...)`'s first
 * argument to its string value, using only the file's own `namespace` and
 * `use` declarations — no autoloader guesswork beyond what PHP itself would
 * do reading that file.
 */
function resolve_producer_class_constant(string $contents, string $shortName, string $constant): ?string
{
    if (preg_match('/^namespace\s+([^;]+);/m', $contents, $namespaceMatch) !== 1) {
        return null;
    }

    $fqcn = null;

    if (preg_match('/^use\s+([^;]+\\\\'.preg_quote($shortName, '/').');/m', $contents, $useMatch) === 1) {
        $fqcn = trim($useMatch[1]);
    } elseif (! in_array($shortName, ['self', 'static'], true)) {
        $fqcn = trim($namespaceMatch[1]).'\\'.$shortName;
    }

    if ($fqcn === null || ! class_exists($fqcn)) {
        return null;
    }

    try {
        $value = (new ReflectionClass($fqcn))->getConstant($constant);
    } catch (Throwable) {
        return null;
    }

    return is_string($value) ? $value : null;
}

/**
 * @return list<string>
 */
function ledger_mapping_keys(): array
{
    /** @var array<string, array<string, mixed>> $mappings */
    $mappings = Config::get('ventpay.ledger.mappings', []);

    $keys = [];

    foreach ($mappings as $group => $events) {
        foreach (array_keys($events) as $event) {
            $keys[] = $group.'.'.$event;
        }
    }

    return $keys;
}

it('minden könyvelési leképzésnek van kibocsátója, vagy kimondott halasztása', function () {
    $produced = produced_event_names();

    $orphans = array_values(array_filter(
        ledger_mapping_keys(),
        fn (string $key): bool => ! in_array($key, $produced, true)
            && ! array_key_exists($key, AWAITING_PRODUCER),
    ));

    expect($orphans)->toBe([], implode("\n", [
        'Van olyan könyvelési leképzés, amit soha semmi nem sütne el: '.implode(', ', $orphans),
        'Ez a hibaosztály CSENDES — a hiányzó tétel nem dob kivételt, a mérleg egyensúlyban marad,',
        'és a kötelezettség örökre a számlán ül. Vagy kösd be a kibocsátót, vagy írd a',
        'AWAITING_PRODUCER listára egy emberi kapu hivatkozásával.',
    ]));
});

it('a halasztási lista nem rohad meg', function () {
    $produced = produced_event_names();

    $stale = array_values(array_filter(
        array_keys(AWAITING_PRODUCER),
        fn (string $key): bool => in_array($key, $produced, true),
    ));

    expect($stale)->toBe([], 'Ezeknek MÁR van kibocsátójuk, le a listáról: '.implode(', ', $stale));
});

it('minden halasztás megnevezi, mire vár', function () {
    // Üres lista is helyes állapot — az utolsó halasztás #96 (c)-vel 2026-09-29-én
    // kikerült róla. Az itteni assertion azért fut a foreach ELŐTT is, hogy egy
    // üres AWAITING_PRODUCER esetén se maradjon a teszt nulla állítással — az
    // Pestben „risky", nem zöld (PR #91 review NIT).
    expect(AWAITING_PRODUCER)->toBeArray();

    foreach (AWAITING_PRODUCER as $event => $reason) {
        expect($reason)->toMatch('/HUMAN-QUEUE #\d+|^M\d/', "A(z) {$event} halasztása nem hivatkozik sem emberi kapura, sem fázisra.");
    }
});

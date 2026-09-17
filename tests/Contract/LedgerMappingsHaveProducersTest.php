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
    // A fizetett token-vásárlás folyamata nem létezik: a token-csomag egy
    // `one_time` katalógus-tétel, a pénz bizonylaton át érkezik, és a Metering
    // modul darabszámot számol, pénznemet nem ismer. A kötelezettség
    // feloldásához tokenenkénti érték kell, amit senki nem árazott be.
    'token_package.purchased' => 'HUMAN-QUEUE #52 — a token-lánc ÁFA-kezelése és a tokenenkénti érték',
    'tokens.consumed' => 'HUMAN-QUEUE #52 — a token-lánc ÁFA-kezelése és a tokenenkénti érték',
    'tokens.expired' => 'HUMAN-QUEUE #52 — a token-lánc ÁFA-kezelése és a tokenenkénti érték',

    // A hatból ez a legsúlyosabb, és nem fázis-kérdés. A `finalized`, `.paid`,
    // `.uncollectible` és `.voided` MIND kibocsátásra kerül — a `credited` az
    // egyetlen, ami nem. A bevétel tehát bemegy, és soha nem jön ki: a 4100 és
    // a 2100 minden kiállított helyesbítő összegével túl van. Nem adathiány,
    // hanem be nem kötött kibocsátó — és a bekötés előtt a könyvelő szava kell,
    // mert az ÁFA visszafordítása nem automatikus (Áfa tv. 77. § (7)).
    'billing_document.credited' => 'HUMAN-QUEUE #55 — a helyesbítő ledger-ága, a #1 számlatükör-jóváhagyása után',

    // A PSP díja a Stripe balance transaction sorain érkezik, amit ma nem
    // olvasunk be. A díj nélkül a 1200-as bankszámla a BRUTTÓT mutatja, a
    // valóságban viszont a nettó érkezik meg.
    'psp_fee.observed' => 'M5 — a Stripe balance transaction beolvasása nincs megírva',
    'dispute.fee_charged' => 'M5 — a Stripe balance transaction beolvasása nincs megírva',
];

/**
 * Az `app/` alatt kibocsátott esemény-nevek.
 *
 * Csak a szó szerinti `new OutboxEvent('név')` alakot látja: nevesített
 * argumentum vagy konstans esetén a kibocsátó láthatatlan marad. A hibairány
 * viszont biztonságos — a leképzés árvának látszik, és a teszt HANGOSAN bukik,
 * nem csendben átenged. A két dinamikus kibocsátó
 * (`DatabaseSubscriptions::eventNameFor()`, `DatabaseDunningProcesses`)
 * `subscription.*` és `dunning.*` neveket ad, amikre ma egyetlen leképzés sem
 * kulcsol — ha valaha fog, a nevét ide vagy a halasztási listára kell írni.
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

        preg_match_all(
            "/new OutboxEvent\(\s*'([a-z0-9_.]+)'/",
            (string) file_get_contents($file->getPathname()),
            $matches,
        );

        foreach ($matches[1] as $name) {
            $names[] = $name;
        }
    }

    return array_values(array_unique($names));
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
    foreach (AWAITING_PRODUCER as $event => $reason) {
        expect($reason)->toMatch('/HUMAN-QUEUE #\d+|^M\d/', "A(z) {$event} halasztása nem hivatkozik sem emberi kapura, sem fázisra.");
    }
});

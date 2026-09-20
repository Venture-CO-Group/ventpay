<?php

declare(strict_types=1);

/**
 * Egy tábla EGY modulé — és a szomszéd a szerződésen át kérdezi.
 *
 * A `ModuleBoundariesTest` névtereket néz, tehát egy `use` sort meg tud fogni.
 * **Egy nyers táblanévnek nincs névtere.** Ez a vakfolt kétszer engedett át
 * ugyanolyan hibát: a `DatabaseFiscalIssuance` egyszer a `billing_documents`-et
 * és a `customers`-t olvasta közvetlenül (azt egy korábbi review fogta meg,
 * kézzel), most pedig a `billing_document_credits`-et — és a második reviewer
 * kellett hozzá, megint.
 *
 * A tizedik tiltás ettől nem lesz kevésbé blokkoló. Ez a teszt a tiltás
 * mérhető alakja: minden táblához EGY modul tartozik, és ha kettő nyúl hozzá,
 * az vagy hiba, vagy egy kimondott, indokolt kivétel.
 *
 * MIÉRT A HASZNÁLATBÓL SZÁRMAZTATJUK a tulajdonost, és nem listából: egy
 * nyolcvan soros kézi térkép a következő migrációnál elavul, és az elavulása
 * néma. Így viszont a szabály önmagát tartja karban — egy új tábla az első
 * olvasójáé, és a MÁSODIK olvasó az, ami megszólal.
 *
 * AMIT EZ A TESZT MÉR, pontosan: a MÁSODIK olvasót. Nem a tulajdonlást — egy
 * tábla, amihez pontosan egy, de NEM a gazdája nyúl, átmegy rajta. Ha a
 * Billingben nem volna saját `credits()` helper, ez a teszt zöld lett volna
 * pont azon a sértésen, amiért megíródott. A tulajdonlás kimondása egy kézi
 * térkép volna, ami némán rohad; a második olvasó viszont mindig jel.
 *
 * AMIT NEM LÁT: változóból összerakott táblanevet, és nyers `DB::select`/
 * `DB::statement` SQL-t. Az Eloquent `protected $table` lyukat viszont nem
 * kell befoltoznia — más modul MODELLJÉT használni névtér-import, tehát azt a
 * `ModuleBoundariesTest` fogja. A kettő így egészíti ki egymást, és ezt
 * érdemes tudni, mielőtt valaki harmadszor javítja meg ugyanazt.
 *
 * ÉS AMIT SZÁNDÉKOSAN NEM NÉZ: az `app/Console`-t. A karbantartó parancsok
 * (`ventpay:prune-kernel` és társai) hét modul tábláját olvassák nyersen, és
 * ez ÜZEMELTETÉSI eszköz, nem üzleti logika — de a hallgatás legyen kimondott
 * kizárás, ne a bejárás mellékhatása. Hogy ezek a parancsok a modulok
 * szerződésein át dolgozzanak-e, külön kérdés; a PHASE.md BACKLOG-ja hordozza.
 */

/**
 * Melyik modul melyik táblát nevezi meg, `table('…')` vagy `->from('…')`
 * alakban.
 *
 * @return array<string, list<string>> tábla => a hivatkozó modulok
 */
function tables_by_module(): array
{
    $byTable = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app/Modules')));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $path = $file->getPathname();

        if (preg_match('#/app/Modules/([A-Za-z]+)/#', $path, $module) !== 1) {
            continue;
        }

        preg_match_all(
            "/(?:->|::)(?:table|from|join|leftJoin|rightJoin)\(\s*'([a-z_][a-z0-9_]*)'/",
            (string) file_get_contents($path),
            $matches,
        );

        foreach ($matches[1] as $table) {
            $byTable[$table][$module[1]] = true;
        }
    }

    return array_map(
        fn (array $modules): array => array_values(array_keys($modules)),
        $byTable,
    );
}

/**
 * A kimondott kivételek: táblák, amiket több modul JOGGAL nevez meg.
 *
 * Mindegyik mellé indok tartozik, és mindegyik azért fér bele, mert a tábla a
 * PLATFORM-é — a kernelé, amit minden modul ismer —, nem egy szomszéd üzleti
 * moduljáé.
 *
 * @var array<string, string>
 */
const SHARED_TABLES = [
    // ÜRES, és ez a lista legerősebb állapota: ma egyetlen tábla sincs, amihez
    // két modul nyúlna. A kernel tábláit (`tenants`, `outbox_events`,
    // `audit_logs`, `idempotency_keys`) sem kellett kivenni — mindegyiket a
    // Platform SAJÁT infrastruktúrája kezeli, a többi modul pedig szerződésen
    // át éri el őket. Pontosan így kellene kinéznie.
    //
    // Ha ide valaha kerül sor, az egy DÖNTÉS: valaki megnevezte, melyik tábla
    // kivétel és miért. Az üresség viszont nem tétlenség — a fenti teszt
    // minden új kereszthivatkozásra megszólal.
];

it('egy táblát EGY modul nevez meg, vagy a kivétel ki van mondva', function () {
    $crossings = [];

    foreach (tables_by_module() as $table => $modules) {
        if (count($modules) < 2 || array_key_exists($table, SHARED_TABLES)) {
            continue;
        }

        sort($modules);
        $crossings[] = $table.' ← '.implode(', ', $modules);
    }

    expect($crossings)->toBe([], implode("\n", [
        'Egy tábla, amihez több modul nyúl:',
        ...$crossings,
        '',
        'A tizedik tiltás: modulhatárt csak a másik modul Domain rétege keresztez.',
        'Egy nyers táblanévnek NINCS névtere, tehát a ModuleBoundariesTest nem látja —',
        'ez a teszt azért van, mert ez a vakfolt már kétszer engedett át ugyanolyan hibát.',
        '',
        'Vagy kérdezd a szomszéd modul szerződésén át, vagy — ha a tábla tényleg a',
        'kernelé — írd a SHARED_TABLES listára, indokkal.',
    ]));
});

it('a kivétellista nem rohad meg', function () {
    // Egy kivétel, amire már nincs szükség, ugyanolyan rossz, mint egy hiányzó:
    // azt állítja, hogy egy határ átjárható, holott ma senki nem jár át rajta.
    $shared = tables_by_module();

    $stale = array_values(array_filter(
        array_keys(SHARED_TABLES),
        fn (string $table): bool => count($shared[$table] ?? []) < 2,
    ));

    expect($stale)->toBe([], 'Ezekhez MÁR csak egy modul nyúl, le a listáról: '.implode(', ', $stale));
});

it('minden kivétel megmondja, MIÉRT fér bele', function () {
    // A lista ma ÜRES, és ez az állítás emiatt csak a jövőre szól — de a Pest
    // egy állítás nélküli tesztet kockázatosnak jelöl, és joggal: egy teszt,
    // ami semmit nem mér, ugyanúgy zöld, mint egy, ami mér.
    expect(SHARED_TABLES)->toBeArray();

    foreach (SHARED_TABLES as $table => $reason) {
        expect(trim($reason))->not->toBe('', "A(z) {$table} kivétele nincs megindokolva.");
    }
});

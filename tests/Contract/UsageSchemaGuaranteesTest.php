<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Amit a SÉMA ígér a fogyasztási sorokról — kimondva, nem elhitt.
 *
 * Ez a fájl egy mérésből született. A review huszonnégy mutációt futtatott a
 * packet tesztjein: tizenkettőt megöltek, és a TÚLÉLŐK MIND ADATBÁZIS-SZINTŰ
 * GARANCIÁK voltak. Az egyedi indexet — amit a commit üzenete a valódi
 * versenyvédelemnek nevez —, az idegen kulcsot, a két CHECK-et, a triggert és
 * a grant-eket egyenként ki lehetett venni úgy, hogy a százhúsz teszt mind
 * zöld maradt.
 *
 * Nem véletlen, hanem egy hiányzó tesztFAJTA. Egy versenyhelyzet ellen szóló
 * egyedi indexet nem lehet viselkedéssel megfogni: szekvenciálisan a
 * megelőző ellenőrzés kapja el a duplikátumot, az index sosem tüzel. Amit meg
 * lehet fogni, az hogy a kényszer LÉTEZIK. Ugyanaz a gondolat, mint a
 * `RowLevelSecurityTest`-ben.
 */
function usage_indexes(): array
{
    return DB::table('pg_indexes')->where('tablename', 'usage_records')->pluck('indexname')->all();
}

/**
 * @return list<string>
 */
function usage_constraints(string $table): array
{
    return DB::select(
        'select conname from pg_constraint
         where conrelid = ?::regclass',
        [$table]
    );
}

it('a REFERENCIA mérőnként egyedi — az index, nem az ellenőrzés', function () {
    // A jelentő egy külső szolgáltatás, és minden ilyen újrapróbál: két
    // egyidejű jelentés mindegyike „még nincs sor"-t lát. Ezt versenyhelyzet
    // nélkül csak az adatbázis tudja eldönteni — az előzetes ellenőrzés a
    // szekvenciális esetet fogja, a párhuzamosat nem.
    expect(usage_indexes())->toContain('usage_records_one_per_reference');
});

it('a MENNYISÉG pozitív és korlátos, az adatbázis szerint is', function () {
    // A padló: nulla nem jelentés, hanem a hiánya; negatív pedig helyesbítés
    // lenne, amit ez a tábla nem tud kifejezni. A plafon: egy jelentés, amit
    // semmilyen egységár nem tud megszorozni, a futást akasztja meg — és a
    // tábla append-only, DELETE jog nincs.
    $names = array_map(fn (object $c): string => $c->conname, usage_constraints('usage_records'));

    expect($names)->toContain('usage_records_quantity_is_positive')
        ->and($names)->toContain('usage_records_quantity_is_sane');
});

it('a KISZÁMLÁZOTT sor létező bizonylatra mutat', function () {
    // „Melyik számla terhelte ezt" — a mező egyetlen létezési oka. Idegen
    // kulcs nélkül bárhova mutathatna, és a kérdésre nem lenne válasz.
    $names = array_map(fn (object $c): string => $c->conname, usage_constraints('usage_records'));

    expect($names)->toContain('usage_records_billed_on_a_real_document');
});

it('a VISSZAVONÁS indokot követel', function () {
    $names = array_map(fn (object $c): string => $c->conname, usage_constraints('usage_records'));

    expect($names)->toContain('usage_records_void_has_a_reason');
});

it('az APPEND-ONLY trigger él, és a tényeket nevesítve védi', function () {
    $triggers = DB::table('pg_trigger')
        ->where('tgrelid', DB::raw("'usage_records'::regclass"))
        ->where('tgisinternal', false)
        ->pluck('tgname')
        ->all();

    expect($triggers)->toContain('ventpay_usage_records_append_only');

    /** @var object{src: string} $function */
    $function = DB::selectOne("select prosrc as src from pg_proc where proname = 'ventpay_usage_is_append_only'");

    // Oszloponként, mert a védelem oszloponként igaz. A lista rövidülése
    // pontosan az a változás, ami senkinek nem tűnik fel.
    foreach (['id', 'subscription_id', 'meter_key', 'quantity', 'occurred_at', 'recorded_at', 'sequence'] as $column) {
        expect($function->src)->toContain('new.'.$column.' is distinct from old.'.$column);
    }

    // És amit a review talált: egy kiszámlázott sort DB-szinten vissza lehetett
    // vonni, mert az őr csak a hivatkozás MEGVÁLTOZÁSÁRA tüzelt. A szabály —
    // hogy egy kiszámlázott hibát helyesbítő bizonylattal javítunk — így egy
    // `if`-en állt egyetlen metódusban.
    expect($function->src)->toContain('its document cannot change')
        ->and($function->src)->toContain('not by voiding it')
        ->and($function->src)->toContain('does not come back')
        // A referencia egyetlen nevesített módon változhat: kitakarással,
        // kiszámlázott soron, egyszer, és soha nem vissza.
        ->and($function->src)->toContain('may only be redacted, once');
});

it('az alkalmazás-szerep nem törölhet fogyasztást és nem írhat mérőt', function () {
    // A megőrzést a tulajdonosi kapcsolat végzi. Egy bizonyíték, amit a
    // kérés-útvonal el tud tüntetni, nem bizonyíték — és egy utólag átírt
    // aggregáció visszamenőleg átárazza a még ki nem számlázott fogyasztást.
    foreach ([['usage_records', 'delete'], ['meters', 'update'], ['meters', 'delete']] as [$table, $privilege]) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            [$table, $privilege]
        );

        expect($result->granted)->toBeFalse("A(z) {$table} táblán {$privilege} jog van");
    }
});

it('a MÉRŐ aggregációja zárt halmaz', function () {
    $names = array_map(fn (object $c): string => $c->conname, usage_constraints('meters'));

    expect($names)->toContain('meters_known_aggregation');
});

it('a fogyasztási táblák bérlőre zártak', function () {
    // A `RowLevelSecurityTest` a listát őrzi; ez azt, hogy ez a két tábla
    // tényleg rajta van, mert ők hordozzák a pénz mögötti bizonyítékot.
    expect(Config::get('ventpay.tenancy.scoped_tables'))
        ->toContain('usage_records')
        ->toContain('meters');
});

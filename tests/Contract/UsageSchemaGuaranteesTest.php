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
 * versenyvédelemnek nevez —, az idegen kulcsot, a CHECK-eket, a triggert és a
 * grant-eket egyenként ki lehetett venni úgy, hogy a százhúsz teszt mind zöld
 * maradt.
 *
 * Nem véletlen, hanem egy hiányzó tesztFAJTA. Egy versenyhelyzet ellen szóló
 * egyedi indexet nem lehet viselkedéssel megfogni: szekvenciálisan a megelőző
 * ellenőrzés kapja el a duplikátumot, az index sosem tüzel. Amit meg lehet
 * fogni, az hogy a kényszer LÉTEZIK. Ugyanaz a gondolat, mint a
 * `RowLevelSecurityTest`-ben.
 *
 * A második mérés tanulsága pedig az, hogy a NÉV nem elég: az idegen kulcsot
 * `check (true)`-ra cserélve, a plafont 10^12-ről 10^17-re emelve és a padlót
 * `> -1000000`-ra lazítva a teszt korábbi alakja mindhárom esetben zöld
 * maradt. Egy kényszer, ami a megfelelő néven szerepel és mást csinál, átment.
 * Ezért a DEFINÍCIÓ is állítva van.
 */

/**
 * @return list<string>
 */
function usage_indexes(): array
{
    return DB::table('pg_indexes')->where('tablename', 'usage_records')->pluck('indexname')->all();
}

/**
 * A kényszerek neve ÉS definíciója.
 *
 * @return array<string, string>
 */
function usage_constraints(string $table): array
{
    $rows = DB::select(
        'select conname, pg_get_constraintdef(oid) as definition from pg_constraint where conrelid = ?::regclass',
        [$table]
    );

    $constraints = [];

    foreach ($rows as $row) {
        $constraints[(string) $row->conname] = (string) $row->definition;
    }

    return $constraints;
}

it('a REFERENCIA mérőnként egyedi — az index, nem az ellenőrzés', function () {
    // A jelentő egy külső szolgáltatás, és minden ilyen újrapróbál: két
    // egyidejű jelentés mindegyike „még nincs sor"-t lát. Ezt versenyhelyzet
    // nélkül csak az adatbázis tudja eldönteni — az előzetes ellenőrzés a
    // szekvenciális esetet fogja, a párhuzamosat nem.
    expect(usage_indexes())->toContain('usage_records_one_per_reference')
        ->and(usage_indexes())->toContain('usage_records_unbilled_partial');

    // És a DIGESTEN, nem a nyers referencián: az utóbbi kitakarható, tehát az
    // egyediséget hordozva a kitakarás felszabadítaná a batch-et, és ugyanaz a
    // fogyasztás MÁSODSZOR is kiszámlázódna.
    expect(usage_constraints('usage_records')['usage_records_one_per_reference'] ?? '')
        ->toContain('reference_digest');
});

it('a MENNYISÉG pozitív és korlátos, az adatbázis szerint is', function () {
    // A padló: nulla nem jelentés, hanem a hiánya; negatív pedig helyesbítés
    // lenne, amit ez a tábla nem tud kifejezni. A plafon: egy jelentés, amit
    // semmilyen egységár nem tud megszorozni, a futást akasztja meg — és a
    // tábla append-only, DELETE jog nincs.
    $constraints = usage_constraints('usage_records');

    expect($constraints['usage_records_quantity_is_positive'] ?? '')->toContain('quantity > 0')
        ->and($constraints['usage_records_quantity_is_sane'] ?? '')->toContain('1000000000000');
});

it('a KISZÁMLÁZOTT sor létező bizonylatra mutat', function () {
    // „Melyik számla terhelte ezt" — a mező egyetlen létezési oka. Idegen
    // kulcs nélkül bárhova mutathatna, és a kérdésre nem lenne válasz.
    $definition = usage_constraints('usage_records')['usage_records_billed_on_a_real_document'] ?? '';

    expect($definition)->toContain('FOREIGN KEY')
        ->and($definition)->toContain('billing_documents');
});

it('a VISSZAVONÁS indokot követel', function () {
    expect(usage_constraints('usage_records')['usage_records_void_has_a_reason'] ?? '')
        ->toContain('void_reason');
});

it('az APPEND-ONLY trigger él, és a záradékait is állítjuk, nem csak az üzenetét', function () {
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
    foreach ([
        'id', 'subscription_id', 'meter_key', 'quantity',
        'occurred_at', 'recorded_at', 'sequence', 'reference_digest',
    ] as $column) {
        expect($function->src)->toContain('new.'.$column.' is distinct from old.'.$column);
    }

    // A ZÁRADÉKOK maguk, nem az üzenetük. Mérve: a két kitakarási feltételt
    // kivéve a teszt korábbi alakja zöld maradt — pedig az elsővel egy
    // kiszámlázott sor referenciája TETSZŐLEGES értékre átírható, a másodikkal
    // pedig a kitakarás visszafordítható.
    expect($function->src)->toContain("'[retention]-' || old.id::text")
        ->and($function->src)->toContain("old.reference like '[retention]-%'")
        ->and($function->src)->toContain('has already been billed')
        ->and($function->src)->toContain('not by voiding it')
        ->and($function->src)->toContain('does not come back');
});

it('az alkalmazás-szerep nem törölhet fogyasztást és nem írhat mérőt', function () {
    // A megőrzést a tulajdonosi kapcsolat végzi. Egy bizonyíték, amit a
    // kérés-útvonal el tud tüntetni, nem bizonyíték — és egy utólag átírt
    // aggregáció visszamenőleg átárazza a még ki nem számlázott fogyasztást.
    foreach ([
        ['usage_records', 'delete'],
        ['usage_records', 'truncate'],
        ['meters', 'update'],
        ['meters', 'delete'],
    ] as [$table, $privilege]) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            [$table, $privilege]
        );

        expect($result->granted)->toBeFalse("A(z) {$table} táblán {$privilege} jog van");
    }
});

it('az alkalmazás-szerep a REFERENCIÁT nem írhatja, csak a számlázást és a visszavonást', function () {
    // A kitakarás a tulajdonosé, ahogy a törlés is. Táblaszintű UPDATE joggal a
    // kérés-útvonal visszakapta volna azt az írást, amitől szándékosan
    // megfosztottuk — és mérve meg is tette: az app-szerep a megőrzési ablakon
    // kívül, azonnal ki tudott takarni egy kiszámlázott sort.
    $columns = DB::table('information_schema.column_privileges')
        ->where('table_name', 'usage_records')
        ->where('privilege_type', 'UPDATE')
        ->where('grantee', (string) Config::get('ventpay.tenancy.app_role'))
        ->pluck('column_name')
        ->sort()
        ->values()
        ->all();

    expect($columns)->toBe(['billed_on_document_id', 'void_reason', 'voided_at']);
});

it('a MÉRŐ aggregációja zárt halmaz', function () {
    expect(usage_constraints('meters')['meters_known_aggregation'] ?? '')
        ->toContain("'sum'")
        ->toContain("'max'")
        ->toContain("'last'");
});

it('a fogyasztási táblák bérlőre zártak', function () {
    // A `RowLevelSecurityTest` a listát őrzi; ez azt, hogy ez a két tábla
    // tényleg rajta van, mert ők hordozzák a pénz mögötti bizonyítékot.
    expect(Config::get('ventpay.tenancy.scoped_tables'))
        ->toContain('usage_records')
        ->toContain('meters');
});

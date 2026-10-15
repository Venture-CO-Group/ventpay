<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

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
 * Ezért a DEFINÍCIÓ is állítva van — és TELJES EGÉSZÉBEN, mert a részlet sem
 * elég: a plafont `toContain('1000000000000')`-rel állítva a 10^17 is átment,
 * lévén a kisebb szám a nagyobb szövegének részlánca.
 *
 * És a fájl FELÉPÍTI a sémát. A korábbi alak nem: egyetlen `uses()` sem volt
 * benne, tehát azon múlt, hogy a Feature-készlet előbb fut és otthagyja a
 * táblákat. Önmagában, friss adatbázison kilenc állításból nyolc elhasalt — a
 * review első mérése emiatt lett hibás. Egy szerződéses teszt, aminek kell egy
 * másik teszt, hogy zöld legyen, nem szerződés.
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

it('az IDENTITÁS külön táblában egyedi — az index, nem az ellenőrzés', function () {
    // A jelentő egy külső szolgáltatás, és minden ilyen újrapróbál: két
    // egyidejű jelentés mindegyike „még nincs sor"-t lát. Ezt versenyhelyzet
    // nélkül csak az adatbázis tudja eldönteni — az előzetes ellenőrzés a
    // szekvenciális esetet fogja, a párhuzamosat nem.
    //
    // És a DIGESTEN, nem a nyers referencián: az utóbbi kitakarható, tehát az
    // egyediséget hordozva a kitakarás felszabadítaná a batch-et. Külön
    // TÁBLÁBAN pedig azért, mert egy kulcsolt digestnek forgathatónak kell
    // lennie, és két kulcs ugyanannak a referenciának két digestet ad — egy
    // soronkénti oszlop egyedi indexe sosem látná, hogy ugyanaz a jelentés.
    expect(usage_indexes())->toContain('usage_records_unbilled_partial');

    expect(usage_constraints('usage_reference_digests')['usage_reference_digests_one_per_reference'] ?? '')
        // U2b-2 (ADR 0004 §6): one report per WORLD — a consumer sends the same
        // reference to both.
        ->toBe('UNIQUE (tenant_id, livemode, meter_key, reference_digest)');

    // A nyers referencián NINCS többé egyediség: ha maradt volna, egy második,
    // szűkebb válasz létezne arra, hogy „ugyanaz a jelentés-e" — és a packet
    // pontosan ezen bukott el kétszer.
    expect(array_keys(usage_constraints('usage_records')))
        ->not->toContain('usage_records_one_per_reference');

    // Az identitás a jelentéshez van kötve, és vele együtt is megy.
    expect(usage_constraints('usage_reference_digests')['usage_reference_digests_tenant_id_usage_record_id_foreign'] ?? '')
        ->toBe('FOREIGN KEY (tenant_id, usage_record_id) REFERENCES usage_records(tenant_id, id) ON DELETE CASCADE');
});

it('az IDENTITÁS-sort nem lehet átírni és nem lehet törölni', function () {
    // Egy identitás, amit a kérés-útvonal át tud írni, nem identitás; amit ki
    // tud törölni, az felszabadítja a batch-et — ugyanaz a duplakiszámlázás,
    // egy lépéssel odébb.
    foreach (['update', 'delete', 'truncate'] as $privilege) {
        /** @var object{granted: bool} $result */
        $result = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['usage_reference_digests', $privilege]
        );

        expect($result->granted)->toBeFalse("Az identitás-táblán {$privilege} jog van");
    }
});

it('a MENNYISÉG pozitív és korlátos, az adatbázis szerint is', function () {
    // A padló: nulla nem jelentés, hanem a hiánya; negatív pedig helyesbítés
    // lenne, amit ez a tábla nem tud kifejezni. A plafon: egy jelentés, amit
    // semmilyen egységár nem tud megszorozni, a futást akasztja meg — és a
    // tábla append-only, DELETE jog nincs.
    $constraints = usage_constraints('usage_records');

    // Teljes definíció, nem részlánc: a plafon szövegét tartalmazásra állítva
    // a 10^17-re emelt változat is átment volna, mert a rövidebb szám a
    // hosszabbnak részlánca. Az alkalmazásban ugyanez a szám szerepel, és a
    // `DatabaseUsageRecords::MAX_QUANTITY` mellette áll.
    expect($constraints['usage_records_quantity_is_positive'] ?? '')
        ->toBe('CHECK ((quantity > 0))')
        ->and($constraints['usage_records_quantity_is_sane'] ?? '')
        ->toBe("CHECK ((quantity <= '1000000000000'::bigint))");
});

it('a KISZÁMLÁZOTT sor létező bizonylatra mutat', function () {
    // „Melyik számla terhelte ezt" — a mező egyetlen létezési oka. Idegen
    // kulcs nélkül bárhova mutathatna, és a kérdésre nem lenne válasz.
    $definition = usage_constraints('usage_records')['usage_records_billed_on_a_real_document'] ?? '';

    expect($definition)->toContain('FOREIGN KEY')
        ->and($definition)->toContain('billing_documents');
});

it('a VISSZAVONÁS indokot követel — hivatkozással, mindkét irányban (#108)', function () {
    // A `toContain('void_reason')` a `void_reason_ref` miatt bármire igaz lett
    // volna: a feltétel szerkezetét mérjük, nem egy részszót.
    expect(usage_constraints('usage_records')['usage_records_void_has_a_reason'] ?? '')
        ->toContain('(voided_at IS NULL) = (void_reason_ref IS NULL)');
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
        'occurred_at', 'recorded_at', 'sequence',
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

    // + the void reason's reference (#108 (b)).
    expect($columns)->toBe(['billed_on_document_id', 'void_reason_ref', 'voided_at']);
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
        ->toContain('usage_reference_digests')
        ->toContain('meters');
});

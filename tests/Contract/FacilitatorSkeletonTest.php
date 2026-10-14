<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\Payouts;
use App\Modules\Payments\Domain\Payout\FacilitatorNotLive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A v2 csontváz — séma és Null driver (spec 17.1, 23.3).
 *
 * A spec 2.3 mondata a tét: *„a séma, a ledger és a KYC modul már most ezt
 * feltételezi, hogy a v2 ne migráció legyen, hanem KAPCSOLÓ."* Egy csontváz,
 * ami csak három üres tábla, ezt nem teljesíti — a kapcsolónak lennie kell, és
 * annak, amit kikapcsol, meg kell szólalnia.
 *
 * Ezért ez a fájl nem a táblák LÉTÉT méri elsősorban, hanem hogy a hiányzó
 * képesség HANGOS: a `FACILITATOR_LIVE` alapból hamis, és a `Payouts`
 * szerződés Null megvalósítása elutasít, nem üres listát ad. Az M6.0 tanulsága
 * pontosan ez volt egy réteggel odébb: „nem tudom megmondani" és „nem történt
 * semmi" két különböző válasz, és egybeejtve a második hazudik.
 *
 * Amit a csontváz SZÁNDÉKOSAN nem tartalmaz, a `kyc_profiles` kommentjében áll:
 * személyazonosító okmány, annak képe, adóazonosító. Az a ventVault és egy
 * KYC-szolgáltató dolga, nem ezé a táblájé — és egy „majd v2-ben eldöntjük"
 * oszlop ugyanolyan teher, mint egy kitöltött.
 */
it('a FACILITATOR mód alapból ki van kapcsolva', function () {
    // A hatodik kapcsoló, a `CLAUDE.md` 6. pontja szerinti alapértelmezéssel.
    // Egy v2 képesség, ami bekapcsolva születik, nem csontváz, hanem élesítés.
    expect(Config::get('ventpay.live.facilitator'))->toBeFalse();
});

it('a KIFIZETÉS a NULL driveren ELUTASÍT, nem üres listát ad', function () {
    $context = app(TenantContext::class);
    $context->bind(Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'UTC'])->id, Mode::Test);

    // Üres lista visszaadva azt állítaná, hogy a platform nem tartozik semmivel
    // — ami egy facilitator módban nem üzemelő rendszerre nézve igaz, de egy
    // olyan rendszerre nézve, ami majd üzemelni FOG, a legrosszabb fajta
    // igazság: nem lehet megkülönböztetni a „nincs mit kifizetni"-től.
    expect(fn () => app(Payouts::class)->due())->toThrow(FacilitatorNotLive::class);
    expect(fn () => app(Payouts::class)->schedule('alpha', 'HUF'))->toThrow(FacilitatorNotLive::class);
});

it('a három v2 tábla áll, és bérlőre zárt, ahol bérlőé', function () {
    foreach (['kyc_profiles', 'payouts', 'platform_accounts'] as $table) {
        expect(DB::selectOne('select 1 as ok from pg_class where relname = ?', [$table]))
            ->not->toBeNull("Nincs {$table} tábla");
    }

    // A `platform_accounts` a PLATFORMÉ — a facilitator saját szolgáltatói
    // fiókja —, tehát nincs bérlő-oszlopa és nem is lehet rajta bérlő-politika.
    // A másik kettő egy bérlő adata: az egyik a személyazonossága, a másik a
    // neki járó pénz.
    expect(Config::get('ventpay.tenancy.scoped_tables'))
        ->toContain('kyc_profiles')
        ->toContain('payouts')
        ->not->toContain('platform_accounts');
});

it('a KIFIZETÉS pénzoszlopa egész kisegység, nem tizedes', function () {
    // Az első tiltás a sémában. Egy `numeric(12,2)` itt ugyanaz a hiba, mint egy
    // float a kódban, csak nehezebb észrevenni.
    $columns = DB::table('information_schema.columns')
        ->where('table_name', 'payouts')
        ->whereIn('column_name', ['amount_minor', 'currency'])
        ->pluck('data_type', 'column_name');

    expect($columns['amount_minor'] ?? '')->toBe('bigint')
        ->and($columns['currency'] ?? '')->toBe('character');
});

it('a KYC profil oszlopkészlete PONTOSAN ez, és minden új oszlop review-t kíván', function () {
    // ENGEDÉLYEZŐ lista, nem tiltó. Az első alakom nyolc tiltott nevet sorolt,
    // és mérve átengedte a `tax_id`-t, az `iban`-t és a `birth_date`-et — pedig
    // a migráció és a fázisnapló épp azt ígéri, hogy adóazonosítót és születési
    // dátumot nem tartunk. Egy ÁTNEVEZÉS megkerülte az őrt.
    //
    // A repóban van erre erősebb minta, ugyanebből a célból: a
    // `RowLevelSecurityTest` a `gateway_object_owners`-re engedélyező listát
    // használ. Ugyanez itt: ha valaki oszlopot vesz fel, az ezt a sort is
    // átírja, és akkor valaki elolvassa — ami pontosan a packet saját érvelése
    // arról, hogy a sémát egy adatvédelmi átvilágítás olvassa el.
    $columns = DB::table('information_schema.columns')
        ->where('table_name', 'kyc_profiles')
        ->pluck('column_name')
        ->sort()
        ->values()
        ->all();

    expect($columns)->toEqualCanonicalizing([
        'id', 'tenant_id',
        // Ami megválaszolja: kifizethető-e ez a merchant.
        'status', 'provider', 'provider_reference', 'decided_at', 'expires_at',
        'created_at', 'updated_at',
    ]);
});

it('a KIFIZETÉS kényszerei valóban zárnak', function () {
    // A kényszerek a packet fő tervezési tartalma, és semmi nem mérte őket:
    // a `paid_at` konzisztencia kikapcsolva és a pozitív összeg
    // `<> -999999`-re rontva is zöld maradt minden.
    $context = app(TenantContext::class);
    $tenant = Tenant::create(['slug' => 'kifiz', 'name' => 'Kifiz', 'timezone' => 'UTC']);
    $context->bind($tenant->id, Mode::Test);

    $row = fn (array $overrides): array => array_merge([
        'id' => (string) Str::uuid(),
        'tenant_id' => $tenant->id,
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'state' => 'scheduled',
        'idempotency_key' => 'payout-'.Str::random(8),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);

    // Egy szabályos sor átmegy — enélkül a többi állítás arról is szólhatna,
    // hogy semmi nem megy át.
    DB::table('payouts')->insert($row([]));

    // Nulla vagy negatív kifizetés nem kifizetés.
    expect(fn () => DB::transaction(fn () => DB::table('payouts')->insert($row(['amount_minor' => 0]))))
        ->toThrow(QueryException::class);

    // „Kifizetve" időpont nélkül, és időpont „kifizetve" nélkül: mindkettő
    // olyan sor, amiről nem lehet megmondani, mikor mozdult a pénz.
    expect(fn () => DB::transaction(fn () => DB::table('payouts')->insert($row(['state' => 'paid']))))
        ->toThrow(QueryException::class);

    expect(fn () => DB::transaction(fn () => DB::table('payouts')->insert($row(['paid_at' => now()]))))
        ->toThrow(QueryException::class);

    // Ugyanaz a művelet kétszer egy kifizetés, nem kettő.
    $key = 'payout-ismetelt';
    DB::table('payouts')->insert($row(['idempotency_key' => $key]));

    expect(fn () => DB::transaction(fn () => DB::table('payouts')->insert($row(['idempotency_key' => $key]))))
        ->toThrow(QueryException::class);

    // És a pénz nem indulhat sehonnan: ami úton van vagy megérkezett, annak
    // meg kell mondania, MELYIK platform-egyenlegről ment.
    expect(fn () => DB::transaction(fn () => DB::table('payouts')->insert($row([
        'state' => 'sending',
    ]))))->toThrow(QueryException::class);
});

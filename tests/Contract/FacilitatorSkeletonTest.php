<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\Payouts;
use App\Modules\Payments\Domain\Payout\FacilitatorNotLive;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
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
    $context->bind(Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'UTC'])->id);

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

it('a KYC profil nem tart okmányt, csak ÁLLAPOTOT', function () {
    // Amit egy tábla nem tartalmaz, azt csak akkor lehet állítani, ha valaki
    // állítja. Egy okmányszám-oszlop „majd a v2-ben kitöltjük" alapon ugyanúgy
    // PII-kockázat, mint egy kitöltött: a séma az, amit egy adatvédelmi
    // átvilágítás elolvas.
    $columns = DB::table('information_schema.columns')
        ->where('table_name', 'kyc_profiles')
        ->pluck('column_name')
        ->all();

    foreach ([
        'document_number', 'document_image', 'id_number', 'tax_number',
        'date_of_birth', 'address', 'passport', 'national_id',
    ] as $forbidden) {
        expect($columns)->not->toContain($forbidden);
    }
});

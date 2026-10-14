<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Infrastructure\DatabaseReconciliation;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * A ZÁRÁS VISSZANYITÁSA — HUMAN-QUEUE #33, tulajdonosi döntés 2026-09-19.
 *
 * A zárás eddig egyirányú volt, és szándékosan: az `accounting_periods` táblán
 * az alkalmazás-szerepnek nincs `update` és nincs `delete` joga, tehát egy
 * tévesen lezárt hónapot semmi nem tudott visszavenni. Ez a fegyelem helyes
 * volt, a hiánya viszont nem: egy hónap, amit egy elgépelt parancs vagy egy
 * félreértett riport zárt le, örökre zárva maradt, és a következő hónapok
 * rekonciliációja egy hamis végpontra épült volna.
 *
 * A tulajdonos megadta a jogosultságot — és ELUTASÍTOTTA, hogy az
 * alkalmazás-szerep kapja meg (2026-09-21, a második reviewer B1-es
 * blokkolójára). A visszanyitás a TULAJDONOSI kapcsolaton fut, ahogy a #33
 * eredeti szövege mondja; az `accounting_periods` az alkalmazás számára
 * `select` és `insert` marad.
 *
 * **EZÉRT COMMITOL EZ A FÁJL.** Két kapcsolat, két tranzakció: a
 * `RefreshDatabase` visszagördülő tranzakciójában a tulajdonosi kapcsolat nem
 * látná a lezárást, és a teszt olyasmit mérne, ami élesben nem így néz ki. A
 * költséget itt kell megfizetni, nem elkerülni — a döntés következménye pont
 * ez a kétkapcsolatos alak.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'reopen-'.Str::random(6), 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-04-02T09:00:00Z'));

    $this->huf = new Currency('HUF', 0);
    $this->from = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest');
    $this->until = Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest');
});

afterEach(function () {
    Carbon::setTestNow();
    $this->clearCommittedData();
});

function reopening_reconciler(): Reconciliation
{
    return app(Reconciliation::class);
}

/**
 * Egy üres hónap, lefedve — ennyi kell ahhoz, hogy zárható legyen.
 */
function reconciled_month(Carbon $from, Carbon $until, Currency $currency): void
{
    Http::fake(['api.stripe.com/*' => Http::response([
        'object' => 'list', 'has_more' => false, 'data' => [],
    ])]);

    app()->instance(SettledMovements::class, new class implements SettledMovements
    {
        /** @return list<SettledMovement> */
        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
            return [];
        }

        /** @return list<Currency> */
        public function currenciesUsed(): array
        {
            return [];
        }
    });

    app(Reconciliation::class)->run($from, $until, $currency);
}

it('a VISSZANYITOTT hónap megint nyitott — és a futás megint beleírhat', function () {
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();

    reopening_reconciler()->reopen(2026, 3, 'A márciusi zárás egy elgépelt hónapszámmal ment el.', 'sso-anna');

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeFalse();

    // És a futás megint beleírhat — ez az egész visszanyitás értelme.
    reconciled_month($this->from, $this->until, $this->huf);
});

it('a LEZÁRÁS SORA megmarad — a visszanyitás nem törli a nyomot', function () {
    // Nem `delete`, és nem is felülírás: aki a könyvet olvassa, azt lássa,
    // hogy a hónapot lezárták, majd valaki, valamiért, visszanyitotta. Egy
    // eltüntetett zárás egy meg nem történt döntés.
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    $row = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->first();

    expect($row)->not->toBeNull()
        ->and($row->closed_by)->toBe('sso-anna')
        ->and($row->closed_at)->not->toBeNull()
        ->and($row->reopened_by)->toBe('sso-bela')
        ->and($row->reopen_reason)->toBe('Téves zárás')
        ->and($row->reopened_at)->not->toBeNull();
});

it('a visszanyitott hónap ÚJRA ZÁRHATÓ — a meglévő lefedettséggel', function () {
    // Tulajdonosi döntés, 2026-09-21: a zárás előtti befejezett futások
    // TOVÁBBRA IS lefedésnek számítanak. Ha a hónap rendben volt és csak a
    // hónapszám volt rossz, nincs mit újrafuttatni; friss futást követelve a
    // hónap addig állna nyitva, amíg a napi job rá nem fut. Ha a SZÁMOK
    // voltak rosszak, a rekonciliáció újrafuttatása az operátor dolga, és a
    // parancs ezt ki is mondja.
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue()
        // KÉT sor: a zárás történetét a második nem írja felül.
        ->and(DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->count())->toBe(2);
});

it('a MÁSODIK visszanyitás ugyanarra a zárásra nem megy át', function () {
    // Egy megtörtént visszanyitás nem történik meg még egyszer. Az időpontja
    // átírva a nyom hazudna arról, mikor nyílt meg a hónap.
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Mégegyszer', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class);
});

it('NYITOTT hónapot nem lehet visszanyitni', function () {
    expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Nincs mit', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, 'not closed');
});

it('INDOK vagy NÉV nélkül nincs visszanyitás', function () {
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    expect(fn () => reopening_reconciler()->reopen(2026, 3, '   ', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, 'reason')
        ->and(fn () => reopening_reconciler()->reopen(2026, 3, 'Ok', '  '))
        ->toThrow(InvalidArgumentException::class, 'who');
});

it('a visszanyitás AUDITBA kerül, indokkal és névvel', function () {
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'A márciusi zárás egy elgépelt hónapszámmal ment el.', 'sso-bela');

    $row = DB::table('audit_logs')
        ->where('action', 'accounting_period.reopened')
        ->where('resource_id', '2026-03')
        ->first();

    expect($row)->not->toBeNull();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['reopened_by'])->toBe('sso-bela')
        ->and($changes['reason'])->toBe('A márciusi zárás egy elgépelt hónapszámmal ment el.');
});

it('KÉSŐBBI lezárt hónap mellett nem nyitható vissza egy korábbi', function () {
    // Április zárása azt állítja, hogy március végleges. Márciust alóla
    // kihúzva április egy olyan végponton állna, ami már nem áll — és a
    // rendszerben semmi nem mondaná meg, hogy áprilist újra kellene nézni.
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );
    reopening_reconciler()->close(2026, 4, 'sso-anna');

    expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class, '2026-04');
});

it('a PARANCS visszanyit, és kimondja, amit a következő zárás kérni fog', function () {
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $this->artisan('ventpay:reopen-period', [
        '--mode' => 'test',
        'tenant' => $this->tenant->id,
        'year' => 2026,
        'month' => 3,
        '--reason' => 'A márciusi zárás egy elgépelt hónapszámmal ment el.',
        '--operator' => 'sso-bela',
    ])
        ->expectsOutputToContain('2026-03 is open again')
        // A döntés másik fele, kimondva. A tulajdonos 2026-09-21-én úgy
        // döntött, hogy a zárás előtti futások TOVÁBBRA IS lefedésnek
        // számítanak — tehát a parancs nem ígérhet friss futást, viszont
        // meg kell mondania, mikor kell mégis.
        ->expectsOutputToContain('reconcile the month again yourself')
        ->expectsOutputToContain('no later month can be closed')
        ->assertSuccessful();

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('a PARANCS indok vagy név nélkül MEGÁLL, és nem nyit vissza semmit', function () {
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $this->artisan('ventpay:reopen-period', [
        '--mode' => 'test',
        'tenant' => $this->tenant->id, 'year' => 2026, 'month' => 3, '--operator' => 'sso-bela',
    ])->assertFailed();

    $this->artisan('ventpay:reopen-period', [
        '--mode' => 'test',
        'tenant' => $this->tenant->id, 'year' => 2026, 'month' => 3, '--reason' => 'Ok',
    ])->assertFailed();

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('az ALKALMAZÁS-SZEREP a periódus-sorhoz hozzá sem ér — se írni, se törölni', function () {
    // A #33 döntés szó szerinti fele, és ez a teszt az, ami megtartja. Az
    // első alakom oszlopszintű `grant update`-et adott az alkalmazás-szerepnek
    // a három visszanyitás-oszlopra — jó mérnöki érvvel (a row level security
    // alatt marad, és egy tranzakcióban az auditsorral), és egy ÍRÁSBAN
    // RÖGZÍTETT, ezzel ellentétes tulajdonosi döntés ellenében. A reviewer
    // megállította, a tulajdonos pedig azt választotta, amit már leírt.
    //
    // Egy éles adatbázis-szerep jogait nem mérnöki érv tágítja.
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    foreach (['closed_by' => 'sso-valaki', 'reopened_by' => 'sso-valaki', 'month' => 4] as $column => $value) {
        expect(fn () => DB::table('accounting_periods')->where('id', $id)->update([$column => $value]))
            ->toThrow(QueryException::class, 'permission');
    }

    // És törölni sem: egy eltüntetett zárás egy meg nem történt döntés.
    expect(fn () => DB::table('accounting_periods')->where('id', $id)->delete())
        ->toThrow(QueryException::class, 'permission');
});

it('a MÁSODIK visszanyitást az ADATBÁZIS is visszautasítja, nem csak a szolgáltatás', function () {
    // A szolgáltatás zárral és feltételes UPDATE-tel véd, ami a versenyre
    // elég; a trigger az, ami a TULAJDONOSI kapcsolatról érkező nyers írásra
    // is megszólal — és épp az a kapcsolat végzi a visszanyitást, tehát ez
    // nem elméleti út. Amit véd: a visszanyitás PILLANATA nem mozdul, mert az
    // mondja meg, mikortól írhattak megint a futások a hónapba.
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    expect(fn () => DB::connection('pgsql_owner')->table('accounting_periods')->where('id', $id)->update([
        'reopened_at' => now()->addDay(),
    ]))->toThrow(QueryException::class, 'already been reopened');
});

it('a FÉL visszanyitás nem írható be — a három oszlop együtt mozdul', function () {
    // Egy időpont név és indok nélkül olyan hónapot hagyna, ami nyitva van és
    // senki nem nyitotta ki.
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    expect(fn () => DB::connection('pgsql_owner')->table('accounting_periods')->where('id', $id)->update([
        'reopened_at' => now(),
    ]))->toThrow(QueryException::class, 'reopened_consistently');
});

it('a visszanyitás nem előzheti meg a zárást', function () {
    // A pillanat teherhordó: az mondja meg, mikortól írhattak megint a
    // futások a hónapba. A zárás elé állítva a nyom olyat állítana, ami nem
    // történt meg, miközben az `isClosed()` — ami csak a NULL-t nézi —
    // ugyanúgy „nyitott"-at mond.
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    expect(fn () => DB::connection('pgsql_owner')->table('accounting_periods')->where('id', $id)->update([
        'reopened_at' => now()->subYear(),
        'reopened_by' => 'sso-bela',
        'reopen_reason' => 'Visszafelé',
    ]))->toThrow(QueryException::class, 'reopened_after_closing');
});

it('a VISSZANYITOTT hónap fölé nem zárható a KÖVETKEZŐ — a szabály mindkét irányban áll', function () {
    // A második reviewer B2-je, és a legfontosabb tanulsága ennek a packetnek.
    // A `reopen()` megtiltotta, hogy márciust kihúzzuk április alól — de a
    // `close()` semmit nem nézett a korábbi hónapokról, tehát ugyanaz az
    // állapot két ÁRTATLAN paranccsal előállt:
    //
    //   close(március) → reopen(március) → close(április)
    //
    // Április végleges egy nyitott március fölött, a rendszerben semmi nem
    // mondja, hogy áprilist újra kell nézni — és innen márciust már
    // visszanyitni sem lehet, mert nincs álló zárása. Két hibaüzenet nélküli
    // lépés, és nincs kiút.
    //
    // *Egy egyoldalúan kikényszerített invariáns nem invariáns.*
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );

    expect(fn () => reopening_reconciler()->close(2026, 4, 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, '2026-03');

    // És a kijárat ott van, ahol lennie kell: zárd le előbb a korábbit.
    reopening_reconciler()->close(2026, 3, 'sso-anna');
    reopening_reconciler()->close(2026, 4, 'sso-anna');

    expect(reopening_reconciler()->isClosed(2026, 4))->toBeTrue();
});

it('a SOHA NEM ZÁRT korábbi hónap nem akadály — különben a könyv el sem indulna', function () {
    // A megkülönböztetés, ami nélkül a fenti szabály használhatatlan volna:
    // csak egy VISSZANYITOTT hónap blokkol. Egy hónap, amit soha nem zártak
    // le, minden első zárás előtt ott van — február, január, és minden előtte.
    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );

    reopening_reconciler()->close(2026, 4, 'sso-anna');

    expect(reopening_reconciler()->isClosed(2026, 4))->toBeTrue();
});

it('az ÉVHATÁRON is áll a sorrend — decemberi zárás alól novembert nem húzzuk ki', function () {
    // A `(year * 12 + month)` aritmetika ezért van: a `month > ?` alak éven
    // belül helyes volna és az évhatáron csendben átengedne.
    Carbon::setTestNow(Carbon::parse('2027-01-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2026-11-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-12-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );
    reopening_reconciler()->close(2026, 11, 'sso-anna');

    reconciled_month(
        Carbon::parse('2026-12-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2027-01-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );
    reopening_reconciler()->close(2026, 12, 'sso-anna');

    expect(fn () => reopening_reconciler()->reopen(2026, 11, 'Téves', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class, '2026-12');

    // És visszafelé is: 2027 januárja a 2026 decemberi fölött.
    reopening_reconciler()->reopen(2026, 12, 'Téves', 'sso-bela');

    // Az óra előbb, mert egy JÖVŐBE nyúló ablak futása nem számít lefedésnek
    // — és akkor nem a sorrendi őrt mérnénk, hanem a lefedettséget.
    Carbon::setTestNow(Carbon::parse('2027-02-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2027-01-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2027-02-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );

    expect(fn () => reopening_reconciler()->close(2027, 1, 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, '2026-12');
});

it('a MÁSIK BÉRLŐ zárása nem akadály, és a hónapját sem lehet visszanyitni', function () {
    // Sem a `standingClose()`, sem a két sorrendi őr nem szűr `tenant_id`-ra:
    // kizárólag a row level security tartja őket. Ez ma helyes — de ez az a
    // hely, ahol egy elrontott policy vagy egy jövőbeli admin-nézet csendben
    // átengedne, és a visszanyitás a tulajdonosi kapcsolaton fut, ahol a
    // tenant-változót KÉZZEL kell elhelyezni.
    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-anna');

    $beta = Tenant::create(['slug' => 'beta-'.Str::random(6), 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($beta->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $beta->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_beta', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Beta', 'created_at' => now(), 'updated_at' => now(),
    ]);

    // Alfa márciusa zárva van; Bétáé nincs — tehát Béta nem tudja visszanyitni.
    expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Idegen hónap', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class, 'not closed');

    // És Alfa áprilisi zárása nem blokkolja Béta márciusát.
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    reconciled_month(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );
    reopening_reconciler()->close(2026, 4, 'sso-anna');

    $this->context->bind($beta->id, Mode::Test);

    reconciled_month($this->from, $this->until, $this->huf);
    reopening_reconciler()->close(2026, 3, 'sso-cili');

    // Alfánál április zárva van, Bétánál nincs — Béta márciusa visszanyitható.
    reopening_reconciler()->reopen(2026, 3, 'Béta saját tévedése', 'sso-cili');

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeFalse();

    // Alfáé viszont érintetlen.
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();
});

/**
 * A zárás és a visszanyitás ugyanazon a záron megy át.
 *
 * Amit a mérés mondott meg, és amit egy komment állított helyette: a
 * `lockForUpdate` MÁRCIUS sorára kerül, a `close(április)` viszont márciushoz
 * hozzá sem ér — sima `SELECT`-tel olvassa (ami Postgresben soha nem torlódik
 * egy sorzáron), és egy MÁSIK sorba szúr be. A két tranzakció diszjunkt
 * sorokat fog, tehát semmi nem sorosítja őket, és READ COMMITTED alatt
 * mindkettő ellenőrzése átmegy a másik commitja előtt felvett snapshoton.
 *
 * A második reviewer reprodukálta a végállapotot: április végleges egy nyitott
 * március fölött, mindkét parancs sikeres, hibaüzenet sehol — és onnan
 * márciust visszanyitni sem lehet.
 *
 * Egy advisory lock az egyetlen, ami ezen átér, mert a két művelet KÉT KÜLÖN
 * KAPCSOLATON fut: a zárás az alkalmazásén, a visszanyitás a tulajdonosién.
 *
 * Ez a két teszt nem versenyt játszik le — az nem determinisztikus —, hanem
 * azt méri, hogy a zárat tényleg megfogják: a záron kívülről tartva mindkét
 * művelet `lock_timeout`-ba fut.
 */
/**
 * Egy KÜLÖN adatbázis-session, a tulajdonos hitelesítő adataival.
 *
 * A `DB::connection('pgsql_owner')` ugyanaz a példány, amit a visszanyitás
 * használ — egy session a saját advisory lockját mindig megkapja, tehát azzal
 * nem lehet kívülről zárat tartani. Ez a klón viszont valódi második session.
 */
function probe_connection(): Connection
{
    config()->set('database.connections.owner_probe', config('database.connections.pgsql_owner'));

    DB::purge('owner_probe');

    return DB::connection('owner_probe');
}

/**
 * @return array{0: int, 1: int} a kétintes advisory-lock kulcs
 */
function period_lock_key(string $tenantId): array
{
    // A NÉVTÉR A KÓDBÓL, nem egy második literálból: két külön leírva a teszt
    // egy elcsúszás után más zárat tartana, mint amit a kód megfog. Piros
    // lenne — a művelet átmenne, nem dobna —, tehát önellenőrző, de egy
    // konstans olcsóbb, mint egy önellenőrzésre bízott egyezés.
    $row = DB::selectOne(
        'select hashtext(?) as namespace, hashtext(?) as tenant',
        [DatabaseReconciliation::PERIOD_LOCK_NAMESPACE, $tenantId],
    );

    return [(int) $row->namespace, (int) $row->tenant];
}

it('a ZÁRÁS megfogja a bérlő periódus-zárját', function () {
    reconciled_month($this->from, $this->until, $this->huf);

    $holder = DB::connection('pgsql_owner');

    $holder->beginTransaction();
    $holder->statement('select pg_advisory_xact_lock(?, ?)', period_lock_key($this->tenant->id));

    try {
        // `statement_timeout`, nem `lock_timeout`, és nem `set local`: a zárás
        // a SAJÁT tranzakcióját nyitja, tehát egy `set local` a tesztéből nem
        // érne el odáig — az első alakom emiatt nem elhasalt, hanem ÁLLT. A
        // `statement_timeout` session-szintű, és a várakozó utasítást
        // megszakítja, bármilyen zárra vár.
        DB::statement("set statement_timeout = '500ms'");

        expect(fn () => reopening_reconciler()->close(2026, 3, 'sso-anna'))
            ->toThrow(QueryException::class);
    } finally {
        DB::statement('set statement_timeout = 0');
        $holder->rollBack();
    }

    // És a hónap nem zárult le: a zárás a záron megállt, nem mellette ment el.
    expect(reopening_reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('a VISSZANYITÁS is ugyanazt a zárat fogja meg', function () {
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');

    // EGY HARMADIK kapcsolat tartja a zárat. Nem az alkalmazásé, mert a
    // visszanyitás visszautasítja, ha a hívónak nyitott tranzakciója van
    // (és jó, hogy visszautasítja) — és nem is az, amelyiken a visszanyitás
    // fut, mert egy session a saját zárát megkapja.
    $holder = probe_connection();

    $holder->beginTransaction();
    $holder->statement('select pg_advisory_xact_lock(?, ?)', period_lock_key($this->tenant->id));

    try {
        DB::connection('pgsql_owner')->statement("set statement_timeout = '500ms'");

        expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Téves', 'sso-bela'))
            ->toThrow(QueryException::class);
    } finally {
        DB::connection('pgsql_owner')->statement('set statement_timeout = 0');
        $holder->rollBack();
        $holder->disconnect();
    }

    // És a hónap érintetlen maradt.
    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a MÁSIK bérlő zárja nem áll az útban', function () {
    // A zár bérlőre szól. Két bérlő egyidejű hó végi zárása a szokásos eset,
    // és nem sorban állhat egymás mögött.
    reconciled_month($this->from, $this->until, $this->huf);

    $beta = Tenant::create(['slug' => 'lock-'.Str::random(6), 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $holder = DB::connection('pgsql_owner');
    $holder->beginTransaction();
    $holder->statement('select pg_advisory_xact_lock(?, ?)', period_lock_key($beta->id));

    try {
        DB::statement("set statement_timeout = '2s'");

        reopening_reconciler()->close(2026, 3, 'sso-anna');
    } finally {
        DB::statement('set statement_timeout = 0');
        $holder->rollBack();
    }

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a VISSZANYITÁS nem vehet részt a hívó tranzakciójában', function () {
    // A visszanyitás a tulajdonosi kapcsolaton COMMITOL, az auditsor az
    // alkalmazásén. Egy hívó tranzakciójából indítva annak a visszagördülése
    // CSAK az auditsort venné vissza — a hónap nyitva maradna, nyom nélkül.
    // Pont az az eredmény, ami ellen ez az egész funkció létezik.
    reconciled_month($this->from, $this->until, $this->huf);

    reopening_reconciler()->close(2026, 3, 'sso-anna');

    DB::beginTransaction();

    try {
        expect(fn () => reopening_reconciler()->reopen(2026, 3, 'Téves', 'sso-bela'))
            ->toThrow(RuntimeException::class, 'cannot take part');
    } finally {
        DB::rollBack();
    }

    expect(reopening_reconciler()->isClosed(2026, 3))->toBeTrue();
});

<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Metering\Domain\UnknownMeter;
use App\Modules\Metering\Domain\UsageReferenceReused;
use App\Modules\Metering\Infrastructure\DatabaseUsageRecords;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A mérés maga: mérők, aggregáció, és ami a fogyasztást bizonyítékká teszi.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $customer = app(Customers::class)->create('Mérő Kft.')->id;

    $plan = $catalogue->createPlan('ventstudio', 'api', 'API');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id,
        $huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(5, $huf), 'api_calls'),
    );
    $catalogue->publish($version->id);

    $this->usage = app(UsageRecords::class);
    $this->usage->defineMeter('api_calls', unit: 'hívás');

    $subscription = app(Subscriptions::class)->create(
        customerId: $customer,
        planVersionId: $version->id,
        currency: 'HUF',
    );

    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $this->subscriptionId = $subscription->id;
});

afterEach(fn () => Carbon::setTestNow());

function report_usage(int $quantity, string $reference, ?string $meter = null, ?Carbon $at = null): object
{
    return test()->usage->record(
        subscriptionId: test()->subscriptionId,
        meterKey: $meter ?? 'api_calls',
        quantity: $quantity,
        occurredAt: $at ?? Carbon::now(),
        reference: $reference,
    );
}

/**
 * Egy jelentés identitásának helyesírásai, kulcsazonosító szerint.
 *
 * @return list<string>
 */
function identity_keys(string $recordId): array
{
    return DB::table('usage_reference_digests')
        ->where('usage_record_id', $recordId)
        ->orderBy('digest_key_id')
        ->pluck('digest_key_id')
        ->all();
}

function rotate_to_v2(): void
{
    config()->set('ventpay.metering.reference_key_id', 'v2');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'v2' => 'ventpay-testing-usage-digest-key-002',
    ]);
}

function unbilled_quantity(): int
{
    return test()->usage->unbilledFor(test()->subscriptionId)['api_calls']['quantity'];
}

/**
 * Egy bukó utasítás Postgresben az EGÉSZ tranzakciót abortálja (SQLSTATE
 * 25P02) — a tesztét is, amit a `RefreshDatabase` nyitott. A kényszer-bukást
 * tehát BEÁGYAZOTT tranzakcióban kell kiváltani, ami savepoint: onnan csak a
 * savepoint görög vissza, és a teszt utáni minden más állítás értelmes marad.
 * Enélkül a következő tesztfájl a saját bérlőjének beszúrásán hasal el, és a
 * hiba oda mutat, ahol semmi baj nincs.
 */
function refuses_at_the_database(callable $write, string $because): void
{
    // A kivétel ÜZENETE is számít: négy különböző garanciát őrzünk ugyanezzel a
    // segéddel, és bármelyik zöld maradna, ha a bukás egészen máshonnan jönne —
    // mondjuk egy idegen kulcs sértéséből.
    expect(fn () => DB::transaction($write))->toThrow(QueryException::class, $because);
}

it('a mérő definiálása IDEMPOTENS', function () {
    // Egy telepítési szkript így működik: minden futásnál kimondja, mi legyen.
    $this->usage->defineMeter('api_calls', unit: 'hívás');
    $this->usage->defineMeter('api_calls', unit: 'hívás');

    expect(DB::table('meters')->where('key', 'api_calls')->count())->toBe(1);
});

it('ISMERETLEN aggregációt nem talál ki', function () {
    expect(fn () => $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'atlag'))
        ->toThrow(InvalidArgumentException::class);
});

it('KULCS nélküli mérő nincs', function () {
    expect(fn () => $this->usage->defineMeter('  ', unit: 'db'))->toThrow(InvalidArgumentException::class);
});

it('a SUM aggregáció összead', function () {
    report_usage(10, 'a');
    report_usage(15, 'b');

    expect($this->usage->unbilledFor($this->subscriptionId)['api_calls']['quantity'])->toBe(25);
});

it('a MAX aggregáció a legnagyobb egyedi leolvasást veszi', function () {
    // Mérőóra, nem számláló: a vevő a legrosszabb pillanatért fizet, nem a
    // pillanatok összegéért — csúcs-férőhely, csúcs-tárhely.
    $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'max');

    report_usage(120, 'nap-1', 'tarhely');
    report_usage(80, 'nap-2', 'tarhely');
    report_usage(95, 'nap-3', 'tarhely');

    expect($this->usage->unbilledFor($this->subscriptionId)['tarhely']['quantity'])->toBe(120);
});

it('a LAST aggregáció az utolsó MEGTÖRTÉNT leolvasást veszi, nem az utoljára érkezettet', function () {
    // Szint, nem darabszám. És a sorrend a MEGTÖRTÉNÉSÉ: egy késve beérkező
    // régi leolvasás nem írhatja felül a frissebbet.
    $this->usage->defineMeter('felhasznalok', unit: 'fő', aggregation: 'last');

    report_usage(50, 'majus-1', 'felhasznalok', Carbon::parse('2026-05-01T10:00:00+02:00'));
    report_usage(70, 'majus-20', 'felhasznalok', Carbon::parse('2026-05-20T10:00:00+02:00'));
    // KÉSVE érkezik, de RÉGEBBI.
    report_usage(30, 'majus-10', 'felhasznalok', Carbon::parse('2026-05-10T10:00:00+02:00'));

    expect($this->usage->unbilledFor($this->subscriptionId)['felhasznalok']['quantity'])->toBe(70);
});

it('ISMERETLEN mérőre nem fogad jelentést', function () {
    expect(fn () => report_usage(10, 'x', 'nincs_ilyen'))->toThrow(UnknownMeter::class);
});

it('NULLA vagy negatív mennyiséget nem fogad', function () {
    expect(fn () => report_usage(0, 'nulla'))->toThrow(InvalidArgumentException::class);
    expect(fn () => report_usage(-5, 'negativ'))->toThrow(InvalidArgumentException::class);
});

it('REFERENCIA nélkül nincs jelentés', function () {
    expect(fn () => report_usage(10, '   '))->toThrow(InvalidArgumentException::class);
});

it('UGYANAZ a referencia MÁS mennyiséggel elutasítva', function () {
    report_usage(10, 'batch-1');

    expect(fn () => report_usage(11, 'batch-1'))->toThrow(UsageReferenceReused::class);
});

it('UGYANAZ a referencia MÁSIK előfizetésre elutasítva', function () {
    // Ugyanannak a bérlőnek két előfizetése: a referencia névtere a MÉRŐ, nem
    // az előfizetés — a másik mozgását visszaadva ez az előfizetés nem lenne
    // megterhelve.
    report_usage(10, 'batch-1');

    $other = app(Subscriptions::class)->create(
        customerId: app(Customers::class)->create('Másik Kft.')->id,
        planVersionId: DB::table('prices')->value('plan_version_id'),
        currency: 'HUF',
    );

    expect(fn () => $this->usage->record(
        subscriptionId: $other->id,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::now(),
        reference: 'batch-1',
    ))->toThrow(UsageReferenceReused::class);
});

it('az ISMÉTELT jelentés a MEGLÉVŐ sort adja vissza, nem hibát', function () {
    $first = report_usage(10, 'batch-1');
    $again = report_usage(10, 'batch-1');

    expect($again->id)->toBe($first->id)
        ->and(DB::table('usage_records')->count())->toBe(1);
});

it('a jelentés BIZONYÍTÉK: a tényeit nem lehet átírni', function () {
    $record = report_usage(10, 'batch-1');

    // Csak a számlázási hivatkozás mozdulhat; minden más az adatbázis szerint
    // sem.
    // A JOGOSULTSÁG utasítja el, nem a trigger: az alkalmazás-szerep csak
    // három oszlopra kapott UPDATE-et, tehát a mennyiség átírása már azelőtt
    // elbukik, hogy a trigger szóhoz jutna. Ez erősebb, mint a korábbi alak.
    refuses_at_the_database(
        fn () => DB::table('usage_records')->where('id', $record->id)->update(['quantity' => 99]),
        'permission denied',
    );

    refuses_at_the_database(
        fn () => DB::table('usage_records')->where('id', $record->id)->delete(),
        'permission denied',
    );
});

it('MÁSIK bérlő jelentése nem látszik', function () {
    report_usage(10, 'batch-1');

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    expect($this->context->runFor($beta->id, fn (): array => $this->usage->unbilledFor($this->subscriptionId), Mode::Test))
        ->toBe([]);
});

it('AZONOS másodpercben érkezett leolvasások sorrendje a BESZÚRÁSÉ', function () {
    // Az `occurred_at` `timestamp(0)`: azonos másodpercbe eső leolvasások
    // megkülönböztethetetlenek általa, és a döntetlent korábban a VÉLETLEN uuid
    // döntötte el. Mérve: 10 → 20 → 30 sorrendben rögzítve a `last` húszat
    // adott. A számla összege nem volt determinisztikus.
    //
    // Az azonosítókat CSÖKKENŐ sorrendbe állítjuk: uuid szerint rendezve az
    // utolsóként rögzített sor lenne az első, tehát a hibás megvalósítás
    // MINDIG elbukik, nem háromból egyszer. Véletlen azonosítókkal ez a teszt
    // maga is szerencsén múlna — pontosan azon a hibán, amit mér.
    $this->usage->defineMeter('felhasznalok', unit: 'fő', aggregation: 'last');

    $descending = ['ffffffff-0000-4000-8000-000000000003',
        'ffffffff-0000-4000-8000-000000000002',
        'ffffffff-0000-4000-8000-000000000001'];

    Str::createUuidsUsing(function () use (&$descending): UuidInterface {
        return Uuid::fromString(array_shift($descending) ?? (string) Uuid::uuid4());
    });

    $at = Carbon::parse('2026-05-10T10:00:00+02:00');

    report_usage(10, 'egy', 'felhasznalok', $at);
    report_usage(20, 'ketto', 'felhasznalok', $at);
    report_usage(30, 'harom', 'felhasznalok', $at);

    Str::createUuidsNormally();

    $unbilled = $this->usage->unbilledFor($this->subscriptionId)['felhasznalok'];

    expect($unbilled['quantity'])->toBe(30)
        // A teljes sorrend, nem csak az utolsó elem: így egy véletlenszerű
        // rendezés nem tud szerencséből átmenni.
        ->and($unbilled['record_ids'])->toBe([
            'ffffffff-0000-4000-8000-000000000003',
            'ffffffff-0000-4000-8000-000000000002',
            'ffffffff-0000-4000-8000-000000000001',
        ]);
});

it('a VOID kiveszi a jelentést a számításból, de a sort meghagyja', function () {
    // Egy elgépelt jelentés különben véglegesen megakasztaná a számlázást: a
    // tábla append-only, és nincs DELETE jog. A sor marad, kimondja, hogy
    // visszavonták és miért — a törlés a bizonyítékot vinné magával.
    $record = report_usage(9_000, 'elgepelt');

    $this->usage->void($record->id, 'a jelentő nanoszekundumot küldött');

    expect($this->usage->unbilledFor($this->subscriptionId))->toBe([])
        ->and(DB::table('usage_records')->where('id', $record->id)->exists())->toBeTrue()
        // The reason by reference (#108 (b)): on its own retention, not on the row.
        ->and(DB::table('usage_records')->where('id', $record->id)->value('void_reason'))->toBeNull()
        ->and(app(Reasons::class)->find((string) DB::table('usage_records')->where('id', $record->id)->value('void_reason_ref')))
        ->toBe('a jelentő nanoszekundumot küldött');

    // És nyomot hagy: egy szám, ami megváltozott, magyarázat nélkül pont az,
    // amit ez a tábla megelőzni hivatott.
    $audit = DB::table('audit_logs')->where('action', 'usage_record.voided')->first();
    $changes = json_decode((string) $audit->changes, true);

    expect($audit)->not->toBeNull()
        // A szabad szöveg a `void_reason` oszlopon él (saját, meglévő helye —
        // ezt a csomagot nem bántja), az auditba csak hivatkozás kerül
        // (HUMAN-QUEUE #72 kiterjesztés, koordinátori NIT 4 kapcsán talált
        // további eset).
        ->and($changes)->not->toHaveKey('reason')
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe('a jelentő nanoszekundumot küldött');
});

it('a VOID egy tranzakcióban írja a sort, az indoklást és az auditot — egy sikertelen audit-írás semmit nem hagy maga után (koordinátori SHOULD)', function () {
    $record = report_usage(9_001, 'elgepelt-2');

    app()->instance(AuditLog::class, new class implements AuditLog
    {
        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if ($action === 'usage_record.voided') {
                throw new RuntimeException('simulated audit failure');
            }
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void {}
    });
    // `UsageRecords` is `scoped`: already resolved once in `beforeEach` with
    // the REAL `AuditLog` built in. Forgetting it is what makes the next
    // resolution see the fake.
    app()->forgetInstance(UsageRecords::class);

    $reasonsBefore = DB::table('reasons')->count();

    expect(fn () => app(UsageRecords::class)->void($record->id, 'a jelentő nanoszekundumot küldött'))
        ->toThrow(RuntimeException::class);

    // No orphan, no half-voided row: the `usage_records` UPDATE and the
    // `reasons` INSERT go down with the same transaction the failed audit
    // write does.
    expect(DB::table('usage_records')->where('id', $record->id)->value('voided_at'))->toBeNull()
        ->and(DB::table('usage_records')->where('id', $record->id)->value('void_reason'))->toBeNull()
        ->and(DB::table('reasons')->count())->toBe($reasonsBefore);
});

it('INDOK nélkül nem lehet visszavonni', function () {
    $record = report_usage(10, 'valami');

    expect(fn () => $this->usage->void($record->id, '  '))->toThrow(InvalidArgumentException::class);
});

it('a VISSZAVONT jelentés nem jön vissza', function () {
    $record = report_usage(10, 'valami');
    $this->usage->void($record->id, 'téves');

    refuses_at_the_database(
        fn () => DB::table('usage_records')->where('id', $record->id)
            ->update(['voided_at' => null, 'void_reason' => null]),
        'does not come back',
    );
});

it('a MÁSKÉNT definiált mérő nem nyelődik el csendben', function () {
    // Egy telepítési szkript, ami `sum`-ról `max`-ra vált, azt hinné, sikerült
    // — a számla meg továbbra is összeadva készülne. Ez nem idempotencia,
    // hanem egy változás, ami némán nem történt meg.
    $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'sum');

    expect(fn () => $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'max'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->usage->defineMeter('tarhely', unit: 'TB', aggregation: 'sum'))
        ->toThrow(InvalidArgumentException::class);

    // Ugyanaz viszont megy, ahogy egy szkripttől elvárható.
    $this->usage->defineMeter('tarhely', unit: 'GB', aggregation: 'sum');

    expect(DB::table('meters')->where('key', 'tarhely')->count())->toBe(1);
});

it('a KORLÁT fölötti mennyiséget a DOMAIN is elutasítja, nem csak a végpont', function () {
    // A HTTP-úton a validáció fogja. Egy jövőbeli importőr vagy batch-betöltő
    // viszont a kontraktuson jön be, és ott nyers adatbázis-hibát kapna —
    // olyat, amivel a hívó nem tud mit kezdeni.
    expect(fn () => report_usage(10_000_000_000_000, 'tul-sok'))
        ->toThrow(InvalidArgumentException::class);
});

it('a MÁR MEGJELÖLT sort nem jelöli meg másodszor', function () {
    // Az őr, ami a kettős jelölést kizárja: a második hívás nullát ad vissza,
    // és a hivatkozás nem mozdul.
    $record = report_usage(10, 'egyszer');

    $documentId = (string) DB::table('billing_documents')->value('id');

    if ($documentId === '') {
        $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');
    }

    expect($this->usage->markBilled([$record->id], $documentId))->toBe(1);

    $second = $this->createBillingDocument($this->tenant->id, 'HUF');

    expect($this->usage->markBilled([$record->id], $second))->toBe(0)
        ->and((string) DB::table('usage_records')->where('id', $record->id)->value('billed_on_document_id'))
        ->toBe($documentId);
});

it('a futás KÖZBEN visszavont sor HANGOSAN bukik, nem csendben duplázódik', function () {
    // Ha egy sor a futás olvasása és a megjelölése közé esően visszavonódik, a
    // trigger dob, és az EGÉSZ `billOne` tranzakció visszagördül: a bizonylat
    // sem marad. Ez a jó irány — a csendes alternatíva egy bizonylat lenne,
    // ami olyan mennyiséget állít, amit a bizonyíték már nem támaszt alá — és
    // öngyógyuló: a következő futás már kiszűri a visszavont sort.
    //
    // Ma véletlen tulajdonság, nem kimondott szabály; ez a teszt mondja ki.
    $record = report_usage(10, 'verseny');
    $documentId = $this->createBillingDocument($this->tenant->id, 'HUF');

    $this->usage->void($record->id, 'a jelentő visszavonta');

    refuses_at_the_database(
        fn () => $this->usage->markBilled([$record->id], $documentId),
        'does not come back',
    );
});

it('a KETTŐSPONTOS mérőkulcs nem ejti egybe két batch identitását', function () {
    // A packet legdrágább hibája, mérve. Az üzenet `mérő . ":" . referencia`
    // volt, a keresés pedig CSAK a digestre szűrt, miközben az egyedi index
    // `(bérlő, mérő, digest)`. A `ventstudio` mérő `api:batch-1` referenciával
    // és a `ventstudio:api` mérő `batch-1` referenciával ugyanazt az üzenetet
    // adta: a második jelentés duplikátumként elnyelődött, a hívó a MÁSIK mérő
    // sorát kapta vissza, és száz egység sosem került számlára.
    $this->usage->defineMeter('ventstudio', unit: 'hívás');
    $this->usage->defineMeter('ventstudio:api', unit: 'hívás');

    $first = report_usage(100, 'api:batch-1', 'ventstudio');
    $second = report_usage(100, 'batch-1', 'ventstudio:api');

    expect($first->id)->not->toBe($second->id)
        ->and($first->meterKey)->toBe('ventstudio')
        ->and($second->meterKey)->toBe('ventstudio:api')
        ->and(DB::table('usage_records')->whereIn('meter_key', ['ventstudio', 'ventstudio:api'])->count())
        ->toBe(2);
});

/*
 * Egy teszt, ami NINCS itt, és miért nincs.
 *
 * A keresés a `meter_key`-re is szűr, mert az egyedi index `(bérlő, mérő,
 * digest)`, és egy az indexénél szűkebb keresés más sorát olvashatja vissza.
 * Erre írtam egy viselkedési tesztet — és megmérve nem harapott: a szűrőt
 * kivéve mind a huszonöt teszt zöld maradt. Nem is tud harapni, mert a mérő
 * BENNE VAN a digest üzenetében, tehát két mérő digestje sosem esik egybe,
 * tehát a szűrőnek nincs mit kiszűrnie. A szűrő rétegzett védelem, nem
 * viselkedés; a mérő identitását a fenti teszt és a `ReferenceDigestTest`
 * rögzített vektorai őrzik. Egy teszt, ami nem tud elbukni, rosszabb a
 * hiányánál: azt állítja, hogy valamit őriz.
 */

it('a kulcsFORGATÁS nem szabadítja fel a korábbi referenciákat', function () {
    // A titkot helyben forgatva minden eddigi digest kiszámíthatatlanná válna,
    // tehát minden korábban jelentett batch újra kiszámlázhatóvá — mérve, két
    // sor, kétszáz egység. Ezért az identitás MINDEN konfigurált kulcs alatt
    // leíródik, és a keresés mindegyiket megkérdezi.
    $before = report_usage(100, 'batch-1');

    expect(identity_keys($before->id))->toBe(['v1']);

    rotate_to_v2();

    // Ugyanaz a batch az új kulcs alatt: felismerve, nem új sor.
    $after = report_usage(100, 'batch-1');

    expect($after->id)->toBe($before->id)
        ->and(DB::table('usage_records')->count())->toBe(1);

    // Egy ÚJ batch mindkét helyesírást megkapja, mert a régi kulcsot ismerő
    // folyamat is csak így tud beleütközni.
    $fresh = report_usage(50, 'batch-2');

    expect(identity_keys($fresh->id))->toBe(['v1', 'v2']);
});

it('a GÖRDÜLŐ DEPLOY közben ugyanaz a batch nem kap két sort', function () {
    // A negyedik kör javítása hozta be, és nem kell hozzá versenyhelyzet. A
    // deploy alatt az ÚJ pod `{v1, v2}`-t ismer és `v2`-vel ír, a RÉGI podon a
    // V2 env még nincs kitöltve, tehát `{v1}`-et ismer. A jelentő újrapróbál,
    // és a régi podra esik. Mérve a javítás előtt: két sor, kétszáz
    // kiszámlázandó egység egyetlen jelentésre.
    //
    // Két különböző kulcs ugyanannak a referenciának KÉT digestet ad, tehát
    // egy soronkénti digest-oszlop egyedi indexe sosem látja, hogy ugyanaz.
    // Ezért van külön identitás-tábla, kulcsonként egy sorral: a régi kulcsot
    // ismerő pod beszúrása a `v1`-es sorba ütközik, és megint az adatbázis
    // dönt, nem az alkalmazás.
    rotate_to_v2();

    $new = report_usage(100, 'batch-1');

    // És most a régi pod, ami a V2 titkot még nem kapta meg.
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);

    $old = report_usage(100, 'batch-1');

    expect($old->id)->toBe($new->id)
        ->and(DB::table('usage_records')->count())->toBe(1)
        ->and(unbilled_quantity())->toBe(100);
});

it('a RÉGI pod által írt batch-et az ÚJ pod is felismeri', function () {
    // A másik sorrend: a jelentés a deploy ELŐTT fut be, az újrapróbálás után.
    $old = report_usage(100, 'batch-1');

    rotate_to_v2();

    $new = report_usage(100, 'batch-1');

    expect($new->id)->toBe($old->id)
        ->and(DB::table('usage_records')->count())->toBe(1)
        ->and(unbilled_quantity())->toBe(100);
});

it('a digest-MIGRÁCIÓ NEM TULAJDONOSKÉNT hangosan megáll', function () {
    // A `usage_records`-on `force row level security` van, ami a tábla
    // tulajdonosára is áll, a migráció pedig nem köt bérlőt — egy sima
    // `count(*)` tehát NULLÁT mond akármilyen tele táblára, és az őr pont azt
    // az esetet engedné át, amiért létezik. Ezért a számolás idejére a FORCE-t
    // le kell venni, amit csak a tulajdonos tud.
    //
    // AMIT EZ MÉR, az a NEM TULAJDONOSI ág: a teszt alapértelmezett kapcsolata
    // az alkalmazás-szerep, tehát az `alter table` jogosultsági hibán bukik,
    // és az őr hangos `RuntimeException`-t ad hamis felmentés helyett. A
    // tulajdonosi ág — ami élesen lefut — itt NINCS megmérve: a dev és a CI
    // tulajdonosa superuser és BYPASSRLS, tehát nála a számolás a FORCE
    // levétele nélkül is őszinte, és a mechanizmus no-op. Megmérni egy nem
    // superuser, de tulajdonos szerep kellene a teszt-adatbázisban.
    report_usage(10, 'egy-sor-eleg');

    $migration = require database_path(
        'migrations/2026_09_28_100000_usage_reference_digest_carries_uniqueness.php'
    );

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'row level security hides part of the table');
});

it('a NAGYBETŰS bérlő-azonosító nem ad második identitást', function () {
    // A bérlő az üzenet része lett, a `tenant_id` viszont `uuid` oszlop, amit a
    // Postgres kanonizál — a digest üzenete ellenben a NYERS szövegformát
    // vitte. A `Str::isUuid` kis- és nagybetűset egyaránt elfogad, a
    // szolgáltatói token `tenantId` claim-je pedig érintetlenül jut el idáig.
    // Mérve a javítás előtt: ugyanaz a bérlő, mérő, referencia és mennyiség két
    // sort adott, kétszáz kiszámlázandó egységgel.
    //
    // Egy helyen kanonizálunk, a `TenantContext::bind()`-ban, hogy egyetlen
    // alattunk lévő rétegnek se kelljen tudnia erről.
    $first = report_usage(100, 'batch-1');

    $this->context->forget();
    $this->context->bind(strtoupper($this->tenant->id), Mode::Test);

    $second = report_usage(100, 'batch-1');

    expect($second->id)->toBe($first->id)
        ->and(DB::table('usage_records')->count())->toBe(1)
        ->and(unbilled_quantity())->toBe(100);
});

it('a keresés WHERE-oszlopai PONTOSAN az egyedi index oszlopai', function () {
    // SZERKEZETI állítás, mert viselkedésből nem megfogható: amíg a mérő benne
    // van a digest üzenetében, két mérő digestje sosem esik egybe, tehát a
    // `meter_key` szűrő kivétele semmilyen teszten nem látszik.
    //
    // PONTOSAN, nem „lefedi". Ennek a tesztnek az előző alakja azt követelte,
    // hogy a `digest_key_id` is szerepeljen a WHERE-ben — az viszont NINCS az
    // egyedi indexben, tehát a keresés szűkebb volt nála, és a teszt a hibát
    // rögzítette a helyén. A szűkebb keresés két hétköznapi forgatási lépésen
    // megölte a végpontot; lásd a két alábbi tesztet.
    //
    // A várt oszloplista magából az INDEXBŐL jön, nem kézzel írva: ha az index
    // változik, ez a teszt a változást követeli, nem elfelejti.
    $indexed = DB::table('pg_index')
        ->join('pg_class', 'pg_class.oid', '=', 'pg_index.indexrelid')
        ->where('pg_class.relname', 'usage_reference_digests_one_per_reference')
        ->value('indkey');

    $columns = DB::table('pg_attribute')
        ->where('attrelid', DB::raw("'usage_reference_digests'::regclass"))
        ->whereIn('attnum', array_map(intval(...), explode(' ', (string) $indexed)))
        ->pluck('attname')
        ->all();

    // A bérlőt és a világot az RLS viszi (ADR 0004), és az üzenetben is benne van.
    $expected = array_values(array_diff($columns, ['tenant_id', 'livemode']));

    sort($expected);
    expect($expected)->toBe(['meter_key', 'reference_digest']);

    $captured = [];

    DB::listen(function ($query) use (&$captured): void {
        if (str_contains($query->sql, 'usage_reference_digests')
            && str_starts_with(strtolower(trim($query->sql)), 'select')) {
            $captured[] = $query->sql;
        }
    });

    report_usage(10, 'szerkezeti');

    expect($captured)->not->toBeEmpty('A jelentés nem kérdezte le az identitás-táblát');

    $where = substr($captured[0], (int) strpos($captured[0], 'where'));

    foreach ($expected as $column) {
        expect($where)->toContain($column);
    }

    // És SEMMI mást az identitás-táblából. Egy extra predikátum sorokat zár ki,
    // amiket az index megenged — ez a szűkebb keresés, ami a B15 volt.
    foreach (['digest_key_id', 'usage_record_id', 'created_at'] as $column) {
        expect($where)->not->toContain($column);
    }
});

it('UGYANAZ a titok két résben nem öli meg a végpontot', function () {
    // A forgatás első fele: az operátor bemásolja a titkot a következő résbe,
    // és csak utána állítja át a kulcsazonosítót. Ilyenkor két rés ugyanazt a
    // digestet adja — mérve a javítás előtt: a többsoros INSERT ÖNMAGÁVAL
    // ütközött az egyedi indexen, és a hívó azt a hibaüzenetet kapta, hogy a
    // sor „nincs ott", holott ott volt.
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'v2' => 'ventpay-testing-usage-digest-key-000',
    ]);

    $record = report_usage(100, 'batch-1');

    // Egy helyesírás, egy sor — és az AKTUÁLIS kulcs nevén, hogy a
    // nyugdíjazás-diagnosztika ne jelentsen élő identitást réginek.
    expect(identity_keys($record->id))->toBe(['v1'])
        ->and(report_usage(100, 'batch-1')->id)->toBe($record->id);
});

it('a kulcsRÉS ÁTNEVEZÉSE nem szabadítja fel a batch-et', function () {
    // A másik hétköznapi lépés: a rés nevet kap (`v1` → `y2026`), a titka
    // marad. A digest ugyanaz, tehát ugyanaz a jelentés — a résnévre is szűrő
    // keresés viszont nem találta meg, az írás meg belefutott az indexbe.
    $before = report_usage(100, 'batch-1');

    config()->set('ventpay.metering.reference_key_id', 'y2026');
    config()->set('ventpay.metering.reference_keys', ['y2026' => 'ventpay-testing-usage-digest-key-000']);

    expect(report_usage(100, 'batch-1')->id)->toBe($before->id)
        ->and(DB::table('usage_records')->count())->toBe(1)
        ->and(unbilled_quantity())->toBe(100);
});

it('NEM KANONIKUS bérlő-azonosítóval hangosan megáll', function () {
    // A `ReferenceDigest` azt írja alá, amit kap — ez helyes, egy KAT vektor a
    // konstrukciót rögzíti, nem a hívó higiéniáját. Tehát a hívónak kell a
    // kanonikus alakot átadnia, és egy UUID-nak több helyesírása van. Ma a
    // `bind()` kanonizál; egy jövőbeli implementáció vagy egy teszt-dupla, ami
    // nem, csendben adna egy batch-nek két identitást. Inkább hangosan.
    $shouting = new class($this->tenant->id) implements TenantContext
    {
        public function __construct(private string $id) {}

        public function has(): bool
        {
            return true;
        }

        public function id(): string
        {
            return strtoupper($this->id);
        }

        public function mode(): Mode
        {
            return Mode::Test;
        }

        public function bind(string $tenantId, Mode $mode): void {}

        public function forget(): void {}

        public function runFor(string $tenantId, Closure $callback, Mode $mode): mixed
        {
            return $callback();
        }
    };

    $records = new DatabaseUsageRecords(
        app(DatabaseManager::class),
        $shouting,
        app(AuditLog::class),
        app(CurrentActor::class),
        app(ReferenceDigest::class),
        app(Reasons::class),
    );

    expect(fn () => $records->record(
        subscriptionId: $this->subscriptionId,
        meterKey: 'api_calls',
        quantity: 10,
        occurredAt: Carbon::now(),
        reference: 'nem-kanonikus',
    ))->toThrow(RuntimeException::class, 'canonical lowercase form');
});

it('a digest-migráció VISSZAGÖRGETÉSE sem hisz egy szűrt nullának', function () {
    // Ugyanaz a hiba, ugyanazon a helyen, egy metódussal odébb: az `up()` őrét
    // a FORCE levételével írtam meg, a `down()`-ét sima `count(*)`-gal. Egy nem
    // superuser tulajdonos mellett az utóbbi NULLÁT lát tele táblán is, tehát
    // átengedi a visszagörgetést — eldobja az összes identitást, és visszateszi
    // az egyediséget a kitakarható referenciára. Pont az az állapot, aminek a
    // megszüntetéséért a migráció létezik. A dev és a CI tulajdonosa superuser,
    // tehát itt sosem derülne ki.
    //
    // Ez a teszt — mint az `up()`-é — a NEM TULAJDONOSI ágat méri: a
    // teszt-kapcsolat az alkalmazás-szerep, ami a FORCE-ot nem tudja levenni,
    // és így hangosan megáll ahelyett, hogy egy hamis nullára hallgatna.
    report_usage(10, 'egy-identitas-eleg');

    $migration = require database_path(
        'migrations/2026_09_28_100000_usage_reference_digest_carries_uniqueness.php'
    );

    expect(fn () => $migration->down())
        ->toThrow(RuntimeException::class, 'row level security hides part of the table');
});

it('az AKTUÁLIS kulcs nyeri az elnevezést akkor is, ha nem ő az első', function () {
    // A B15 javításának új fele. Ha két rés ugyanazt a titkot tartja, egy
    // helyesírás van és egy sor — de a NEVE számít: a nyugdíjazás-diagnosztika
    // a névre jár, és egy élő identitást nem szabad réginek jelentenie.
    //
    // Az „ugyanaz a titok két résben" teszt ezt nem méri, mert ott a `v1`
    // egyszerre első ÉS aktuális, tehát a szabály elhagyása is `v1`-et adna.
    config()->set('ventpay.metering.reference_key_id', 'v2');
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'v2' => 'ventpay-testing-usage-digest-key-000',
    ]);

    expect(identity_keys(report_usage(100, 'batch-1')->id))->toBe(['v2']);
});

it('egy NEM AKTUÁLIS rés rossz neve sem jut el az oszlopig', function () {
    // A `varchar(16)`-ba ütközve a hívó nyers `QueryException`-t kapna, ami a
    // kapcsolat nevét, hostját, portját és adatbázisát is magával viszi — a
    // kérés-útvonalon és a hibalogban. A telepítés-ellenőrző ugyanerre „ok"-ot
    // írt, mert csak az aktuális rés nevét nézte.
    config()->set('ventpay.metering.reference_keys', [
        'v1' => 'ventpay-testing-usage-digest-key-000',
        'ez-a-resnev-huszonket-karakter' => 'ventpay-testing-usage-digest-key-002',
    ]);

    expect(fn () => report_usage(10, 'hosszu-resnev'))
        ->toThrow(RuntimeException::class, 'not a label');
});

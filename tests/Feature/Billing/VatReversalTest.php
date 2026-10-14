<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Az ÁFA visszafordítása behajthatatlan követelésen — HUMAN-QUEUE #1/b,
 * tulajdonosi döntés 2026-09-19.
 *
 * AMI VÁLTOZOTT. A leírás leképzése az M4.1 óta `2100 tartozik` sorral
 * fordította vissza a fizetendő adót, a leírás pillanatában, automatikusan.
 * Az Áfa tv. 77. § (7) szerint viszont a fizetendő adó csökkentése
 * FELTÉTELEKHEZ kötött — a követelésnek ténylegesen behajthatatlannak kell
 * lennie a törvény értelmében, a vevőt értesíteni kell, és mindez okirati
 * bizonyítást kíván. Egyik feltételt sem egy dunning-futás állapítja meg.
 *
 * Amit a rendszer ezután csinál: a leírás a BRUTTÓ összeget viszi ráfordításba
 * (a vevő az adót sem fogja megfizetni, nekünk viszont be kell fizetnünk), és
 * ha később valaki VÉGIGNÉZTE a feltételeket, egy külön, emberi esemény
 * csökkenti a fizetendő adót és ugyanennyivel a korábban elszámolt veszteséget.
 *
 * MIÉRT PARANCS ÉS NEM AUTOMATIZMUS. Ugyanaz az érv, mint a #33 zárás-visszanyitásánál:
 * egy olyan adójogi lépés, amiről csak egy `psql` history tud, ugyanaz a hiba,
 * mint egy automatikus lépés, amiről senki nem döntött. A nyom hiánya. A
 * parancs kötelező indokot kér, auditba ír, és a bizonylaton is nyomot hagy —
 * hogy ne lehessen kétszer megtenni.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->documents = app(BillingDocuments::class);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Egy leírt bizonylat, 12 700 bruttó / 2 700 adó.
 */
function written_off_document(int $tax = 2_700): string
{
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 10_000 + $tax, $tax);

    test()->documents->finalize($documentId);
    test()->documents->writeOff($documentId, 'Dunning kimerült');

    return $documentId;
}

/**
 * @return array<string, mixed>
 */
function last_reversal_event(): array
{
    // `sequence`, nem `created_at` + `id`: befagyasztott óra mellett minden
    // esemény ugyanabban a pillanatban keletkezik, és egy UUID szerinti
    // rendezés nem időrendi.
    $row = DB::table('outbox_events')
        ->where('name', 'billing_document.vat_reversed')
        ->orderByDesc('sequence')
        ->first();

    expect($row)->not->toBeNull('Nem keletkezett `billing_document.vat_reversed` esemény.');

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    return $payload;
}

it('a LEÍRÁS eseménye többé nem hordoz ÁFA-visszafordítást', function () {
    // A `tax_minor` benne MARAD a payloadban — a leképzés nem használja, de az
    // az esemény, amit a #1/b döntés UTÁN egy könyvelő elolvas, mondja meg,
    // mennyi adó ragadt bent. A változás a LEKÉPZÉSBEN van, nem az eseményben.
    written_off_document();

    $row = DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->first();

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['tax_minor'])->toBe(2_700)
        ->and($payload['total_minor'])->toBe(12_700);
});

it('a VISSZAFORDÍTÁS eseményt bocsát ki, az adó összegével', function () {
    $documentId = written_off_document();

    test()->documents->reverseVat($documentId, 'Áfa tv. 77. § (7) feltételei ellenőrizve, 2026/041', 'Teszt Operátor');

    $payload = last_reversal_event();

    expect($payload['billing_document_id'])->toBe($documentId)
        ->and($payload['tax_minor'])->toBe(2_700)
        ->and($payload['currency'])->toBe('HUF')
        ->and($payload['occurred_at'])->toStartWith('2026-04-10T09:00:00');
});

it('csak LEÍRT bizonylaton lehet visszafordítani', function () {
    // Nyílt bizonylaton a követelés él, tehát nincs mit visszafordítani; a
    // kifizetetten az adót be is szedtük. Egy helyesbítő pedig SAJÁT maga
    // viszi vissza az adóalapot — ott a `credited` leképzés `2100 tartozik`
    // sora a helyes, és ez a parancs kétszer csökkentené ugyanazt.
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);

    expect(fn () => test()->documents->reverseVat($documentId, 'Korai', 'Teszt Operátor'))
        ->toThrow(InvalidArgumentException::class, 'uncollectible');
});

it('KÉTSZER nem lehet visszafordítani', function () {
    // Nem csendes átengedés, mint a `writeOff`-nál: azt egy ismételhető futás
    // hívja, ezt egy ember. Egy másodszor kiadott parancs itt tévedés, és a
    // fizetendő adó kétszeri csökkentése adóhiány.
    $documentId = written_off_document();

    test()->documents->reverseVat($documentId, 'Első', 'Teszt Operátor');

    expect(fn () => test()->documents->reverseVat($documentId, 'Második', 'Teszt Operátor'))
        ->toThrow(InvalidArgumentException::class, 'already');

    expect(DB::table('outbox_events')->where('name', 'billing_document.vat_reversed')->count())->toBe(1);
});

it('INDOK nélkül nem lehet visszafordítani', function () {
    $documentId = written_off_document();

    expect(fn () => test()->documents->reverseVat($documentId, '  ', 'Teszt Operátor'))
        ->toThrow(InvalidArgumentException::class, 'reason');
});

it('a visszafordítás AUDITBA kerül, indokkal', function () {
    $documentId = written_off_document();

    test()->documents->reverseVat($documentId, 'Áfa tv. 77. § (7), okirat 2026/041', 'Teszt Operátor');

    $row = DB::table('audit_logs')
        ->where('action', 'billing_document.vat_reversed')
        ->where('resource_id', $documentId)
        ->first();

    expect($row)->not->toBeNull();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['reason'])->toBe('Áfa tv. 77. § (7), okirat 2026/041')
        ->and($changes['tax_minor'])->toBe(2_700);
});

it('ADÓ NÉLKÜLI bizonylaton nincs mit visszafordítani', function () {
    // Fordított adózás esetén nem volt fizetendő adó. Egy nulla összegű
    // esemény a mapperben nulla soros tétellé válna, és a „legalább két sor"
    // hibaüzenet egy teljesen más dologról szólna — hat újrapróbálkozással
    // később, egy dead letterben.
    $documentId = written_off_document(tax: 0);

    expect(fn () => test()->documents->reverseVat($documentId, 'Nincs adó', 'Teszt Operátor'))
        ->toThrow(InvalidArgumentException::class, 'no VAT');
});

it('a PARANCS kötelező indokot kér, és a bérlőre futtat', function () {
    $documentId = written_off_document();

    $this->artisan('ventpay:reverse-vat', [
        'tenant' => $this->tenant->id,
        'document' => $documentId,
        '--reason' => 'Áfa tv. 77. § (7) feltételei ellenőrizve',
        '--operator' => 'Teszt Operátor',
    ])->assertSuccessful();

    expect(last_reversal_event()['tax_minor'])->toBe(2_700);
});

it('a PARANCS indok nélkül MEGÁLL, és nem bocsát ki semmit', function () {
    $documentId = written_off_document();

    $this->artisan('ventpay:reverse-vat', [
        'tenant' => $this->tenant->id,
        'document' => $documentId,
        '--operator' => 'Teszt Operátor',
    ])->assertFailed();

    expect(DB::table('outbox_events')->where('name', 'billing_document.vat_reversed')->count())->toBe(0);
});

it('OPERÁTOR nélkül nem lehet visszafordítani', function () {
    // A parancs egész indoka a nyom. A konzolon nincs bejelentkezett tag,
    // tehát az audit aktora a rendszer — kimondott név nélkül a nyom azt
    // mondja meg, MIÉRT csökkent a fizetendő adó, azt nem, hogy KI döntött
    // így. A második reviewer kérte, és jogosan.
    $documentId = written_off_document();

    expect(fn () => test()->documents->reverseVat($documentId, 'Indok', '  '))
        ->toThrow(InvalidArgumentException::class, 'the person deciding');

    test()->artisan('ventpay:reverse-vat', [
        'tenant' => test()->tenant->id,
        'document' => $documentId,
        '--reason' => 'Indok',
    ])->assertFailed();

    expect(DB::table('outbox_events')->where('name', 'billing_document.vat_reversed')->count())->toBe(0);
});

it('az audit KIMONDJA, hogy a név állított és nem hitelesített', function () {
    $documentId = written_off_document();

    test()->documents->reverseVat($documentId, 'Áfa tv. 77. § (7)', 'Kovács Anna, pénzügy');

    $row = DB::table('audit_logs')
        ->where('action', 'billing_document.vat_reversed')
        ->where('resource_id', $documentId)
        ->first();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    // A mező NEVE mondja meg, mennyit ér: `stated_operator`, nem `operator`.
    expect($changes['stated_operator'])->toBe('Kovács Anna, pénzügy');
});

it('a HELYESBÍTETT bizonylaton csak a MARADÉK adó fordul vissza', function () {
    // A második reviewer második blokkolója, reprodukálva. A helyesbítő a maga
    // `2100 tartozik` sorával már csökkentette a fizetendő adót; a bizonylat
    // eredeti adóját visszafordítva ugyanazt az adót csökkentenénk kétszer.
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);
    test()->documents->credit($documentId, Money::of(5_000, app(Currencies::class)->get('HUF')), 'Reklamáció', 'k-egy');
    test()->documents->writeOff($documentId, 'Dunning kimerült');

    test()->documents->reverseVat($documentId, 'Áfa tv. 77. § (7)', 'Teszt Operátor');

    // 2700 − 1063 = 1637, pontosan az az összeg, amit a reviewer kiszámolt.
    expect(last_reversal_event()['tax_minor'])->toBe(1_637);
});

it('a HELYESBÍTETT bizonylat leírása csak a MARADÉKOT viszi ráfordításba', function () {
    // Ugyanaz egy réteggel odébb: 12 700 leírva egy 5 000-es helyesbítő után
    // a követelést −5 000-re vitte volna, és a veszteséget 5 000-rel túl.
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);
    test()->documents->credit($documentId, Money::of(5_000, app(Currencies::class)->get('HUF')), 'Reklamáció', 'k-egy');
    test()->documents->writeOff($documentId, 'Dunning kimerült');

    $row = DB::table('outbox_events')->where('name', 'billing_document.uncollectible')->orderByDesc('sequence')->first();

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['total_minor'])->toBe(7_700)
        ->and($payload['tax_minor'])->toBe(1_637)
        // És az eredeti szám is benne marad, hogy egy olvasó lássa, miért
        // kisebb a veszteség, mint a számla.
        ->and($payload['document_total_minor'])->toBe(12_700)
        ->and($payload['credited_total_minor'])->toBe(5_000);
});

it('TELJESEN helyesbített bizonylatot nem lehet leírni', function () {
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);
    test()->documents->credit($documentId, Money::of(12_700, app(Currencies::class)->get('HUF')), 'Teljes', 'k-teljes');

    expect(fn () => test()->documents->writeOff($documentId, 'Dunning kimerült'))
        // HUMAN-QUEUE #65 óta a bizonylat `credited` végállapotban van, és a
        // leírás már az állapotnál megáll.
        ->toThrow(InvalidArgumentException::class, 'is credited');
});

/**
 * A HUMAN-QUEUE #65 előtti állapot: nyitott bizonylat, amit helyesbítők
 * teljesen kivezettek. A migráció ezeket nem írja át, tehát a régi ágnak
 * továbbra is dolgoznia kell rajtuk.
 */
it('a RÉGI, nyitva maradt teljesen helyesbített bizonylatot sem lehet leírni', function () {
    $documentId = test()->createFinalizableDocument(test()->tenant->id, 12_700, 2_700);
    test()->documents->finalize($documentId);
    DB::table('billing_documents')->where('id', $documentId)->update([
        'credited_total_minor' => 12_700,
        'credited_tax_minor' => 2_700,
    ]);

    expect(fn () => test()->documents->writeOff($documentId, 'Dunning kimerült'))
        ->toThrow(InvalidArgumentException::class, 'credited in full');
});

it('a PARANCS bizonylat nélkül KILISTÁZZA, ami visszafordításra vár', function () {
    // A #1-es döntés másik fele. A nettó kivezetés helyes — egy követelés,
    // aminek az adóját még nem szereztük vissza, továbbra is követelés —, és
    // pontosan egy következménye van: a visszafordítás arra vár, hogy valaki
    // ESZÉBE JUSSON. Ebben a rendszerben nincs korosítási riport, a
    // rekonciliáció a bankszámlát nézi, nem a követelést, és a parancs
    // bizonylat-azonosítót kér. **Ami nincs kilistázva, az nincs megcsinálva.**
    written_off_document();
    written_off_document();

    // Ez a harmadik nem szerepelhet: fordított adózás, nincs mit visszafordítani.
    written_off_document(tax: 0);

    $this->artisan('ventpay:reverse-vat', ['tenant' => $this->tenant->id])
        ->assertSuccessful()
        ->expectsOutputToContain('Written off, with output tax not yet reversed');

    expect(app(BillingDocuments::class)->awaitingVatReversal())->toHaveCount(2);
});

it('a VISSZAFORDÍTOTT bizonylat lekerül a listáról', function () {
    $documentId = written_off_document();

    expect(app(BillingDocuments::class)->awaitingVatReversal())->toHaveCount(1);

    test()->documents->reverseVat($documentId, 'Áfa tv. 77. § (7) ellenőrizve', 'Teszt Operátor');

    expect(app(BillingDocuments::class)->awaitingVatReversal())->toBe([]);
});

it('a LISTA a LEGRÉGEBBIVEL kezd — annak zárul először az ablaka', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-10T09:00:00Z'));
    $first = written_off_document();

    Carbon::setTestNow(Carbon::parse('2026-06-10T09:00:00Z'));
    $second = written_off_document();

    // És AZUTÁN hozzáérünk a régebbihez. Bármi lehet: egy behajtási kör, egy
    // fizetési kísérlet, egy adminisztrátor megjegyzése — mind mozdítja az
    // `updated_at`-et anélkül, hogy a leírás pillanatán változtatna. Ez a sor
    // teszi a tesztet mérővé: enélkül a két időbélyeg egybeesik, és a lista
    // a ROSSZ oszlop szerint rendezve is zöld.
    Carbon::setTestNow(Carbon::parse('2026-07-01T09:00:00Z'));
    DB::table('billing_documents')->where('id', $first)->update(['updated_at' => Carbon::now()]);

    $waiting = app(BillingDocuments::class)->awaitingVatReversal();

    expect($waiting[0]->id)->toBe($first)
        ->and($waiting[1]->id)->toBe($second);
});

it('ÜRES listára is beszédes, nem néma', function () {
    $this->artisan('ventpay:reverse-vat', ['tenant' => $this->tenant->id])
        ->assertSuccessful()
        ->expectsOutputToContain('No written-off document is waiting');
});

it('a PARANCS nem fordítja vissza az ÁFÁ-t, ha a leírás után pénz érkezett — a követelés megtérült', function () {
    // PR #81 biztonsági review: a leírt bizonylatra utólag befutó fizetés
    // `payment.money_after_close`, és a bizonylat a visszafordítási sorban
    // marad. A megtérült követelés ÁFÁ-ját csökkenteni hamis bevallás.
    $documentId = written_off_document();
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    $method = app(Payments::class)->storePaymentMethod($customerId, 'pm_teszt', 'visa', '4242');

    DB::table('payments')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $documentId,
        'customer_id' => $customerId,
        'payment_method_id' => $method->id,
        'state' => 'succeeded',
        'amount_minor' => 12_700,
        'currency' => 'HUF',
        'gateway_reference' => 'pi_keso',
        'settled_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->artisan('ventpay:reverse-vat', ['tenant' => $this->tenant->id])
        ->expectsOutputToContain('do not reverse')
        ->assertSuccessful();

    $this->artisan('ventpay:reverse-vat', [
        'tenant' => $this->tenant->id,
        'document' => $documentId,
        '--reason' => 'Áfa tv. 77. § (7) feltételei ellenőrizve',
        '--operator' => 'Teszt Operátor',
    ])->expectsOutputToContain('recovered')->assertFailed();

    expect(DB::table('outbox_events')->where('name', 'billing_document.vat_reversed')->count())->toBe(0);
});

it('a TELJESEN VISSZATÉRÍTETT utólagos pénz nem akadályozza a visszafordítást — a követelés nem térült meg', function () {
    $documentId = written_off_document();
    $customerId = (string) DB::table('billing_documents')->where('id', $documentId)->value('customer_id');
    $method = app(Payments::class)->storePaymentMethod($customerId, 'pm_teszt', 'visa', '4242');
    $paymentId = (string) Str::uuid();

    DB::table('payments')->insert([
        'id' => $paymentId, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $documentId,
        'customer_id' => $customerId, 'payment_method_id' => $method->id, 'state' => 'succeeded',
        'amount_minor' => 12_700, 'currency' => 'HUF', 'gateway_reference' => 'pi_keso',
        'settled_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('refunds')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'payment_id' => $paymentId, 'amount_minor' => 12_700,
        'currency' => 'HUF', 'state' => 'succeeded', 'reason_code' => 'money_after_close',
        'gateway_reference' => 're_vissza', 'refunded_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:reverse-vat', [
        'tenant' => $this->tenant->id,
        'document' => $documentId,
        '--reason' => 'Áfa tv. 77. § (7) feltételei ellenőrizve; a késő pénz visszament',
        '--operator' => 'Teszt Operátor',
    ])->assertSuccessful();

    expect(last_reversal_event()['tax_minor'])->toBe(2_700);
});

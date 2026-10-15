<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\PublishedPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * A helyesbítő ledger-ága — HUMAN-QUEUE #55, tulajdonosi döntés 2026-09-19.
 *
 * A `billing_document.credited` leképzése az M4.1 óta a konfigurációban áll, és
 * SOHA nem sült el: a `finalized`, a `paid`, a `voided` és az `uncollectible`
 * mind ki van bocsátva, a `credited` az egyetlen, ami nem. A bevétel tehát
 * bemegy és nem jön ki — a 4100 és a 2100 minden valaha kiállított helyesbítő
 * összegével túl van, és a `payment.refunded` leképzése egy olyan 2400-as
 * kötelezettséget terhel, amit semmi nem hozott létre.
 *
 * A hiba JELE a NULLA. Ezt a `LedgerMappingsHaveProducersTest` mondta ki
 * először, és ez a fájl az, ami leveszi a halasztási listáról.
 *
 * AMIT A GYÁRTÓNAK EL KELL TALÁLNIA, és amiért nem elég egy `INSERT`:
 *
 * 1. az ADÓ része. Egy részleges helyesbítő adótartalmát nem szabad
 *    adókulcsból újraszámolni — az a tizenegyedik tiltás felé vezet, és rossz
 *    is: a bizonylat adója a véglegesítéskor FAGYOTT, egy azóta változott kulcs
 *    nem írhatja át. Az arányosítás a bizonylat SAJÁT befagyott számaiból
 *    történik, a platform largest-remainder allokátorával
 * 2. a KÉT ELLENSZÁMLA. Ami már ki van fizetve, azt vissza kell adni (2400);
 *    ami nincs, az egyszerűen megszűnik követelésnek lenni (1200). A kettő
 *    összege a helyesbítő összege — és a mapper mérlegellenőrzése ezt ingyen
 *    megméri
 * 3. az ÖSSZEG-HATÁR. Többet helyesbíteni, mint amennyi a bizonylaton áll,
 *    negatív követelést csinálna
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->documents = app(BillingDocuments::class);
    $this->huf = app(Currencies::class)->get('HUF');
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Egy véglegesített bizonylat, forintban, 12 700 bruttó / 2 700 adó.
 *
 * Ugyanaz a szám, mint a 05-ös és 06-os aranymintában, szándékosan: ha a
 * gyártó mást állít elő, mint amit az aranyminta vár, az itt látszik meg.
 */
function finalized_document(int $total = 12_700, int $tax = 2_700): string
{
    $documentId = test()->createFinalizableDocument(test()->tenant->id, $total, $tax);

    test()->documents->finalize($documentId);

    return $documentId;
}

/**
 * @return array<string, mixed>
 */
function euro(): Currency
{
    return app(Currencies::class)->get('EUR');
}

function last_credit_event(?string $documentId = null): array
{
    // `sequence`, nem `created_at` + `id`. Az első alakom az utóbbit használta,
    // és a `Carbon::setTestNow` miatt MINDEN esemény ugyanabban a pillanatban
    // keletkezik — a rendezés tehát egy UUID-ra esett vissza, ami nem
    // időrendi. A véletlen felosztások tesztje ezt azonnal megmutatta: az
    // összeg több bizonylat adóját adta össze. Egy „legutóbbi", ami nem a
    // legutóbbi, csendben jó válaszokat ad rossz kérdésekre.
    $query = DB::table('outbox_events')
        ->where('name', 'billing_document.credited')
        ->orderByDesc('sequence');

    if ($documentId !== null) {
        $query->whereRaw("payload->>'billing_document_id' = ?", [$documentId]);
    }

    $row = $query->first();

    expect($row)->not->toBeNull('Nem keletkezett `billing_document.credited` esemény.');

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    return $payload;
}

it('a KIFIZETETLEN bizonylat helyesbítése a KÖVETELÉST engedi el', function () {
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás a szerződéstől', 'k-'.Str::random(10));

    $payload = last_credit_event();

    // Nincs mit visszaadni: a pénz nem érkezett meg. Ami megszűnik, az a
    // követelés — és egy 2400-as kötelezettség ilyenkor egy olyan tartozást
    // állítana, ami soha nem keletkezett.
    expect($payload['total_minor'])->toBe(12_700)
        ->and($payload['tax_minor'])->toBe(2_700)
        ->and($payload['receivable_relief_minor'])->toBe(12_700)
        ->and($payload['refund_due_minor'])->toBe(0)
        ->and($payload['currency'])->toBe('HUF');
});

it('a KIFIZETETT bizonylat helyesbítése VISSZAJÁRÓT állít', function () {
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Teljes visszatérítés', 'k-'.Str::random(10));

    $payload = last_credit_event();

    // A követelés már nem áll — kiegyenlítették —, tehát nincs mit elengedni.
    // Ami keletkezik, az tartozás a vevő felé, amíg a pénz vissza nem megy.
    expect($payload['receivable_relief_minor'])->toBe(0)
        ->and($payload['refund_due_minor'])->toBe(12_700);
});

it('a RÉSZLEGES helyesbítő adótartalma ARÁNYOSÍTVA jön, nem kulcsból', function () {
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Részleges visszatérítés', 'k-'.Str::random(10));

    // 2700 × 5000 / 12700 = 1062,99… — a largest remainder felfelé viszi.
    // Pontosan ez a szám áll a 05-ös aranymintában; ha a gyártó 1062-t adna,
    // az aranyminta és a valódi út két különböző rendszert írna le.
    expect(last_credit_event()['tax_minor'])->toBe(1_063);
});

it('EGYMÁST KÖVETŐ helyesbítők adója BITRE kiadja az eredetit', function (int $total, int $tax, array $amounts) {
    // A tulajdonság, ami miatt a MARADÉKBÓL kell arányosítani és nem az
    // eredetiből: két független kerekítés eltévedhet. A `money.md` egy összeg
    // életében EGY kerekítést enged — itt ez úgy néz ki, hogy minden lépés a
    // maradékot osztja a largest remainder módszerrel, és az utolsó lépés a
    // maradék egészét viszi.
    //
    // A feltétel az, hogy a részletek KIMERÍTSÉK a bizonylatot: ami marad
    // helyesbítetlenül, annak az adója is a bizonylaton marad. (Az első
    // alakomban a részletek 712-t adtak ki 12 700 helyett, és a teszt jogosan
    // bukott — a rossz ADAT nézett ki elromlott KÓDNAK.)
    expect(array_sum($amounts))->toBe($total, 'A részleteknek ki kell meríteniük a bizonylatot.');

    $documentId = finalized_document($total, $tax);
    $creditedTax = 0;

    foreach ($amounts as $amount) {
        test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részlet', 'k-'.Str::random(10));
        $creditedTax += last_credit_event($documentId)['tax_minor'];
    }

    expect($creditedTax)->toBe($tax);
})->with([
    'egyesével, majd a maradék' => [12_700, 2_700, [1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 1, 12_688]],
    'harmadolva' => [100_000, 21_260, [333, 333, 334, 99_000]],
    'minden egység külön' => [7, 1, [1, 1, 1, 1, 1, 1, 1]],
    'egy fillér, majd a többi' => [999_999, 212_766, [1, 999_998]],
    'egyetlen teljes helyesbítő' => [12_700, 2_700, [12_700]],
    'adó nélküli bizonylat' => [10_000, 0, [3_000, 7_000]],
]);

it('VÉLETLEN felosztásokon is bitre kiadja az eredeti adót', function () {
    // A `money.md` property-based tesztet követel mindenre, ami pénzt számol.
    // A fenti esetek kézzel válogatottak — ezek nem: a bizonylat, az adó és a
    // felosztás is sorsolt, és a tulajdonság mindegyiken ugyanaz.
    for ($case = 0; $case < 40; $case++) {
        $total = random_int(1, 5_000_000);
        $tax = random_int(0, $total);

        $amounts = [];
        $left = $total;

        while ($left > 0) {
            $part = random_int(1, $left);
            $amounts[] = $part;
            $left -= $part;
        }

        $documentId = finalized_document($total, $tax);
        $creditedTax = 0;

        foreach ($amounts as $amount) {
            test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részlet', 'k-'.Str::random(10));
            $creditedTax += last_credit_event($documentId)['tax_minor'];
        }

        expect($creditedTax)->toBe($tax, $total.'/'.$tax.' — '.implode('+', $amounts));
    }
});

it('többet helyesbíteni, mint amennyi a bizonylaton áll, NEM lehet', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(12_701, test()->huf), 'Elírás', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class, 'more than');

    // És két lépésben sem: a már helyesbített rész beszámít.
    test()->documents->credit($documentId, Money::of(12_000, test()->huf), 'Első részlet', 'k-'.Str::random(10));

    expect(fn () => test()->documents->credit($documentId, Money::of(701, test()->huf), 'Második részlet', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class, 'more than');
});

it('NULLA vagy negatív helyesbítő nem helyesbítő', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(0, test()->huf), 'Semmi', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => test()->documents->credit($documentId, Money::of(-100, test()->huf), 'Negatív', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class);
});

it('MÁS DEVIZÁBAN helyesbíteni nem lehet', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(100, euro()), 'Rossz deviza', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class);
});

it('INDOK nélkül nem lehet helyesbíteni', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(100, test()->huf), '   ', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class, 'reason');
});

it('PISZKOZATOT nem lehet helyesbíteni', function () {
    // Egy ki nem állított bizonylatot nincs mit helyesbíteni: az összegei még
    // mozognak. A helyesbítő egy MÁSIK bizonylat állítása arról, hogy az első
    // rosszat mondott — ha az első még nem mondott semmit, nincs mit.
    $documentId = test()->createBillingDocument(test()->tenant->id, 'HUF');

    expect(fn () => test()->documents->credit($documentId, Money::of(100, test()->huf), 'Korai', 'k-'.Str::random(10)))
        ->toThrow(InvalidArgumentException::class, 'draft');
});

it('a helyesbítés AUDITBA kerül, indokkal együtt', function () {
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció, 2026/114', 'k-'.Str::random(10));

    $row = DB::table('audit_logs')
        ->where('action', 'billing_document.credited')
        ->where('resource_id', $documentId)
        ->first();

    expect($row)->not->toBeNull();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['reason'])->toBe('Reklamáció, 2026/114')
        ->and($changes['total_minor'])->toBe(5_000);
});

it('a bizonylat ÁLLAPOTA nem mozdul a helyesbítéstől', function () {
    // A helyesbítő nem sztornó. A #8 döntés szerint a TELJES visszatérítés
    // sztornó és a részleges helyesbítő — de az a FISKÁLIS bizonylat kérdése,
    // nem ezé a sorét. Itt a bizonylat marad, ami volt; amit a helyesbítő
    // megváltoztat, az a könyvelés, nem az életút.
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    $after = test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Teljes', 'k-'.Str::random(10));

    expect($after->status)->toBe(DocumentStatus::Paid);
});

it('a helyesbített összeg a BIZONYLATON marad nyilvántartva', function () {
    // Enélkül a határellenőrzés nem tudna mit ellenőrizni, és a maradékból
    // arányosítás sem tudná, mennyi a maradék. Egy külön tábla ugyanezt
    // tudná — de a bizonylat a pénz alanya, és a futó összeg ott a helyén van.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első', 'k-'.Str::random(10));
    test()->documents->credit($documentId, Money::of(2_000, test()->huf), 'Második', 'k-'.Str::random(10));

    $row = DB::table('billing_documents')->where('id', $documentId)->first();

    expect((int) $row->credited_total_minor)->toBe(7_000)
        ->and((int) $row->credited_tax_minor)->toBeGreaterThan(0);
});

it('a helyesbítő ESEMÉNYE a bizonylat saját pillanatát hordozza', function () {
    // Ugyanaz az indok, mint a `finalized`-nél: egy órákat késő relay nem
    // könyvelheti a pénteki helyesbítőt a hétfői árfolyamon.
    $documentId = finalized_document();

    Carbon::setTestNow(Carbon::parse('2026-04-11T16:30:00Z'));
    test()->documents->credit($documentId, Money::of(1_000, test()->huf), 'Késő', 'k-'.Str::random(10));

    expect(last_credit_event()['occurred_at'])->toStartWith('2026-04-11T16:30:00');
});

it('LEÍRT bizonylatot NEM lehet helyesbíteni', function () {
    // A második reviewer blokkolója, reprodukálva. Az első alakom csak a
    // `draft`-ot és a `void`-ot utasította el, az `uncollectible` átment — és
    // egy leírt bizonylat teljes bruttója MÁR kikerült a követelésből. A
    // helyesbítő másodszor vezette volna ki, az ÁFA-visszafordítással együtt
    // pedig másodszor csökkentette volna a fizetendő adót.
    //
    // A tanulság ugyanaz, mint a fagyasztó triggernél egy fájllal odébb:
    // TILTÓLISTÁT írtam ENGEDÉLYEZŐ helyett, és a lista nem volt teljes.
    $documentId = finalized_document();
    test()->documents->writeOff($documentId, 'Dunning kimerült');

    expect(fn () => test()->documents->credit($documentId, Money::of(1_000, test()->huf), 'Késő', 'k-keso'))
        ->toThrow(InvalidArgumentException::class, 'uncollectible');
});

it('VOID bizonylatot sem lehet helyesbíteni', function () {
    $documentId = finalized_document();
    test()->documents->void($documentId, 'Elírás');

    expect(fn () => test()->documents->credit($documentId, Money::of(1_000, test()->huf), 'Késő', 'k-void'))
        ->toThrow(InvalidArgumentException::class, 'void');
});

it('UGYANAZ A KULCS nem ad második helyesbítőt', function () {
    // A harmadik tiltás. Egy kétszer elküldött űrlap, egy újrapróbált job,
    // egy operátor, aki nem látta lefutni az elsőt — mind ugyanez.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-egy');
    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-egy');

    expect(DB::table('billing_document_credits')->where('billing_document_id', $documentId)->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'billing_document.credited')->count())->toBe(1)
        ->and((int) DB::table('billing_documents')->where('id', $documentId)->value('credited_total_minor'))
        ->toBe(5_000);
});

it('MÁSIK KULCS viszont második helyesbítőt ad', function () {
    // A párja: a kulcs nem tiltja a többszöri helyesbítést, csak a véletlent.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első', 'k-egy');
    test()->documents->credit($documentId, Money::of(2_000, test()->huf), 'Második', 'k-ketto');

    expect(DB::table('billing_document_credits')->where('billing_document_id', $documentId)->count())->toBe(2)
        ->and((int) DB::table('billing_documents')->where('id', $documentId)->value('credited_total_minor'))
        ->toBe(7_000);
});

it('KULCS nélkül nem lehet helyesbíteni', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(100, test()->huf), 'Indok', '  '))
        ->toThrow(InvalidArgumentException::class, 'idempotency');
});

it('a HELYESBÍTŐ SORA a felosztást is tárolja, nem csak az összeget', function () {
    // A 13-as aranyminta olyan felosztást állít (relief ÉS refund egyszerre),
    // amit a mai gyártó nem tud előállítani, mert a bizonylat nem tud
    // részfizetésről. A felosztás ezért ÖSSZEGKÉNT tárolódik, nem a státuszból
    // származik olvasáskor: amikor a fizetési oldal meg tudja mondani, mennyi
    // folyt be, ez a sor az, ami jobbat tud mondani — egy tárolt számot egy
    // későbbi sor helyesbíthet, egy származtatott csendben átírja a múltat.
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-sor');

    $row = DB::table('billing_document_credits')->where('billing_document_id', $documentId)->first();

    // ÉS AZ ESEMÉNY EZT A SORT NEVEZI MEG. A számlázás a `credit_id`-re köti a
    // fiskális helyesbítőt (#62) — egy bizonylatot többször lehet helyesbíteni,
    // tehát egy esemény, ami csak a bizonylatot mondja meg, nem tudná
    // megmondani, MELYIK helyesbítőt korrigálja. Null értékkel a hallgató
    // némán visszatér, és a ledger visszaveszi az ÁFÁ-t okirat nélkül.
    expect(last_credit_event($documentId)['credit_id'])->toBe((string) $row->id);

    expect((int) $row->amount_minor)->toBe(5_000)
        ->and((int) $row->tax_minor)->toBe(1_063)
        ->and((int) $row->receivable_relief_minor)->toBe(0)
        ->and((int) $row->refund_due_minor)->toBe(5_000)
        ->and((string) $row->reason)->toBe('Reklamáció');
});

it('a KINTLÉVŐSÉG a helyesbítés után CSÖKKEN', function () {
    // Amire a behajtás és a leírás is ráül.
    $documentId = finalized_document();

    $after = test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-kint');

    expect($after->outstanding()->amountMinor)->toBe(7_700)
        ->and($after->outstandingTax()->amountMinor)->toBe(2_700 - 1_063)
        ->and($after->total->amountMinor)->toBe(12_700, 'A BEFAGYOTT végösszeg nem mozdulhat.');
});

it('a PARANCS kiállít egy helyesbítőt, és kulcs nélkül megáll', function () {
    $documentId = finalized_document();

    test()->artisan('ventpay:credit-document', [
        'tenant' => test()->tenant->id,
        'document' => $documentId,
        'amount' => '5000',
        '--reason' => 'Reklamáció, 2026/114',
        '--key' => 'op-2026-114',
    ])->assertSuccessful();

    expect(last_credit_event($documentId)['total_minor'])->toBe(5_000);

    test()->artisan('ventpay:credit-document', [
        'tenant' => test()->tenant->id,
        'document' => $documentId,
        'amount' => '5000',
        '--reason' => 'Reklamáció, 2026/114',
    ])->assertFailed();

    expect(DB::table('billing_document_credits')->where('billing_document_id', $documentId)->count())->toBe(1);
});

it('a PARANCS a TIZEDES összeget elutasítja, nem csonkolja', function () {
    // `(int) "127.00"` az 127 — forintban a szándékolt összeg századrésze.
    $documentId = finalized_document();

    test()->artisan('ventpay:credit-document', [
        'tenant' => test()->tenant->id,
        'document' => $documentId,
        'amount' => '127.00',
        '--reason' => 'Elírás',
        '--key' => 'op-tizedes',
    ])->assertFailed();

    expect(DB::table('billing_document_credits')->count())->toBe(0);
});

it('UGYANAZ A KULCS MÁS ÖSSZEGGEL nem csendes siker, hanem elutasítás', function () {
    // A második reviewer új blokkolója. Az első alakom a kulcs láttán szó
    // nélkül visszatért — tehát az operátor, aki elgépeli az összeget,
    // észreveszi, javítja és újraküldi UGYANAZT az űrlapot (ugyanazzal a
    // kulccsal), sikert lát, miközben az ELSŐ, rossz összeg áll.
    //
    // A ház saját szabványa ennek az ellenkezője: a `RequireIdempotencyKey` a
    // kérés ujjlenyomatát is tárolja, és ugyanaz a kulcs más kéréssel 422. Ez
    // csak azért nincs lefedve ott, mert az a kernel HTTP-t őriz, a
    // helyesbítőt pedig egy parancs is kiállíthatja.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első', 'k-egy');

    expect(fn () => test()->documents->credit($documentId, Money::of(9_999, test()->huf), 'Elírás', 'k-egy'))
        ->toThrow(InvalidArgumentException::class, 'was already used');

    expect((int) DB::table('billing_documents')->where('id', $documentId)->value('credited_total_minor'))
        ->toBe(5_000);
});

it('a FUTÓ ÖSSZEG és a SOROK összege soha nem csúszik el', function () {
    // A denormalizált akkumulátor és a valódi sorok. A régi feltételes UPDATE,
    // ami egy elszaladást elkapott volna, a javítókörben kikerült (a zár
    // tartja) — de semmi nem mondta ki, hogy a kettőnek egyeznie KELL. A
    // második reviewer szerint ez az egyetlen osztály, amit egyik mutáció sem
    // fogott. Most fogja.
    $documentId = finalized_document(100_000, 21_260);

    foreach ([1, 999, 33_000, 66_000] as $index => $amount) {
        test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részlet', "k-{$index}");
    }

    $row = DB::table('billing_documents')->where('id', $documentId)->first();
    $sums = DB::table('billing_document_credits')
        ->where('billing_document_id', $documentId)
        ->selectRaw('sum(amount_minor) as total, sum(tax_minor) as tax')
        ->first();

    expect((int) $sums->total)->toBe((int) $row->credited_total_minor)
        ->and((int) $sums->tax)->toBe((int) $row->credited_tax_minor);
});

it('a KÖNYVELÉSI BELSŐSÉGEK nem lépik át a bizalmi határot', function () {
    // A `PublishedPayload` TILTÓLISTA, és ez most került valamibe: a két
    // ellenszámla összege — mennyit engedünk el követelésből, mennyi a
    // visszajáró — kiment a fogyasztó appnak, mert senki nem nevezte meg őket.
    // A mellette álló szerződéses teszt sem fogta: az csak azt mérte, hogy
    // minden kimenő eseményhez VAN-E mezőlista, azt soha, hogy a lista egy
    // VALÓDI payloaddal egyezik-e.
    //
    // Ez a teszt a valódi úton keletkezett payloadot méri.
    $documentId = finalized_document();
    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-belso');

    $published = (new PublishedPayload)->of('billing_document.credited', last_credit_event($documentId));

    // A KULCSHALMAZ EGYEZÉSE, nem csak a két belsőség hiánya. A reviewer
    // szerint az első alakom pont abban az eseményben hagyta nyitva a rést,
    // amin a hiba bebizonyosodott: néhány mező meglétét állította és a két
    // belsőség hiányát, a halmazt soha. Így egy HARMADIK új mező ugyanúgy
    // kicsúszna, mint az első kettő.
    /** @var array<string, list<string>> $contract */
    $contract = config('ventpay.webhooks.published_fields');

    expect(array_keys($published))->toEqualCanonicalizing(
        $contract['billing_document.credited'],
        'A publikált alak mezőhalmaza eltér a rögzített szerződéstől.'
    );

    expect($published)->not->toHaveKey('receivable_relief_minor')
        ->and($published)->not->toHaveKey('refund_due_minor')
        // A szabad szöveg jelölve megy ki, nem eldobva: a fogyasztónak tudnia
        // kell, hogy volt indok, és hogy nem küldjük el.
        ->and($published['reason'])->toBe(PublishedPayload::REDACTED)
        // És ami a fogyasztót érdekli, az kimegy.
        ->and($published['total_minor'])->toBe(5_000)
        ->and($published['tax_minor'])->toBe(1_063);
});

it('a helyesbítés AUDITSORA megnevezi a kulcsot', function () {
    // Enélkül egy auditot olvasó nem tudja összekötni a bejegyzést a
    // `billing_document_credits` sorral.
    $documentId = finalized_document();
    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'op-2026-114');

    $row = DB::table('audit_logs')->where('action', 'billing_document.credited')->first();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['idempotency_key'])->toBe('op-2026-114');
});

it('UGYANAZ A KULCS MÁS DEVIZÁBAN sem csendes siker', function () {
    // Az ujjlenyomat deviza-fele mérés nélkül állt: a reviewer kivette, és a
    // teljes `Feature/Billing` zöld maradt. Egy pénz-összehasonlítás mért ág
    // nélkül nem összehasonlítás, csak egy sor.
    //
    // A deviza-ellenőrzés a korai visszatérés UTÁN áll, tehát ezen az úton az
    // ujjlenyomat az EGYETLEN, ami fog.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első', 'k-deviza');

    expect(fn () => test()->documents->credit($documentId, Money::of(5_000, euro()), 'Ugyanannyi, más deviza', 'k-deviza'))
        ->toThrow(InvalidArgumentException::class, 'was already used');
});

it('a NULLA VÉGÖSSZEGŰ bizonylat leírható marad — az nem helyesbítés', function () {
    // A száz százalékos kupon. A leírás nullás kivétele a HELYESBÍTÉSRE szól,
    // nem a nulla kintlévőségre: egy nulla végösszegű bizonylat mindig is
    // csendben leíródott (a mapper a teljesen nulla eseményt elejti), és ezt
    // a viselkedést a javítókör nem változtathatja meg.
    //
    // A reviewer mérte, hogy a nullás kivétel MÁSODIK feltételének mutációja
    // a dunning-fixtúrák átírása után négy tesztből egyet hagyott — és az az
    // egy egy másik fájlban van, amit véletlenül nem írtam át. Ez a teszt a
    // szabályt magát méri, fixtúráktól függetlenül.
    $documentId = finalized_document(0, 0);

    $after = test()->documents->writeOff($documentId, 'Dunning kimerült');

    expect($after->status)->toBe(DocumentStatus::Uncollectible);
});

it('a KIFIZETÉS eseménye megmondja, MENNYIT fizettek — nem csak a végösszeget', function () {
    // HUMAN-QUEUE #66, tulajdonosi döntés 2026-09-20: ÚJ mező, nem átírt.
    // A `total_minor` mindig a bizonylat befagyott végösszegét jelentette (a
    // `finalized` és a `voided` is így viszi), és a `/v1` bővíthető, de nem
    // változtatható. Amit a helyesbítő létrehozott, az egy olyan eset, ahol a
    // kettő eltér: részleges helyesbítő után a vevő a KINTLÉVŐSÉGET fizeti, és
    // egy fogyasztó app, ami a `total_minor`-t olvassa „ennyit fizetett"-ként,
    // többet mutat a valóságnál.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció', 'k-66');
    test()->documents->markPaid($documentId, 'pi_teszt');

    $row = DB::table('outbox_events')->where('name', 'billing_document.paid')->orderByDesc('sequence')->first();

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    expect($payload['total_minor'])->toBe(12_700, 'A befagyott végösszeg jelentése nem mozdulhat.')
        ->and($payload['outstanding_minor'])->toBe(7_700);
});

it('a SZOLGÁLTATÓI hivatkozás nem lépi át a bizalmi határt', function () {
    // A hetedik tiltás: PSP-specifikus mező a publikus API-ban vagy a
    // fogyasztó appban nincs. A `pi_3Oq1aB…` annyira szolgáltató-specifikus,
    // amennyire egy érték csak lehet — megnevezi a Stripe-ot, és egy rá épülő
    // fogyasztó azon a napon törik el, amikor egy bérlő szolgáltatót vált.
    //
    // A tiltólista eddig átengedte, miközben a rögzített mezőlista soha nem
    // említette: az eldobás tehát azt hozza összhangba, ami KIMEGY, azzal,
    // amit valaha ígértünk — nem vesz el dokumentált `/v1` mezőt.
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_titkos_hivatkozas');

    $row = DB::table('outbox_events')->where('name', 'billing_document.paid')->orderByDesc('sequence')->first();

    /** @var array<string, mixed> $payload */
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    // A payloadban BENNE van — a rekonciliáció a mi dolgunk, és ahhoz kell.
    expect($payload['payment_reference'])->toBe('pi_titkos_hivatkozas');

    // A publikált alakból viszont eltűnik.
    $published = (new PublishedPayload)->of('billing_document.paid', $payload);

    expect($published)->not->toHaveKey('payment_reference');

    /** @var array<string, list<string>> $contract */
    $contract = config('ventpay.webhooks.published_fields');

    expect(array_keys($published))->toEqualCanonicalizing($contract['billing_document.paid']);
});

it('a VALÓDI véglegesítési esemény publikált mezői pontosan a rögzített lista (HUMAN-QUEUE #64)', function () {
    $documentId = finalized_document();

    $row = DB::table('outbox_events')->where('name', 'billing_document.finalized')->whereRaw("payload->>'billing_document_id' = ?", [$documentId])->first();
    $payload = json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR);

    $published = (new PublishedPayload)->of('billing_document.finalized', $payload);

    /** @var array<string, list<string>> $contract */
    $contract = config('ventpay.webhooks.published_fields');

    expect(array_keys($published))->toEqualCanonicalizing($contract['billing_document.finalized']);
});

it('a helyesbítő a SAJÁT napján vált át (HUMAN-QUEUE #70 b, tulajdonosi döntés 2026-10-15)', function () {
    // A 2026-09-28-i szabály (alapszámla jegyzése) helyett: a helyesbítő a
    // saját pillanatán vált, a követelés különbözete realizált (ADR 0011).
    $documentId = finalized_document();

    Carbon::setTestNow(Carbon::parse('2026-04-20T09:00:00Z'));
    test()->documents->credit($documentId, Money::of(1_000, test()->huf), 'Később', 'k-fx');

    expect(Carbon::parse(last_credit_event($documentId)['ledger_fx_as_of'])->equalTo(Carbon::parse('2026-04-20T09:00:00Z')))->toBeTrue()
        // A kimenő webhookra nem megy ki — könyvelési belsőség.
        ->and(PublishedPayload::isInternal('ledger_fx_as_of'))->toBeTrue();
});

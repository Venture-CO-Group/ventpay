<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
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
    $this->context->bind($this->tenant->id);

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

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Elállás a szerződéstől');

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

    test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Teljes visszatérítés');

    $payload = last_credit_event();

    // A követelés már nem áll — kiegyenlítették —, tehát nincs mit elengedni.
    // Ami keletkezik, az tartozás a vevő felé, amíg a pénz vissza nem megy.
    expect($payload['receivable_relief_minor'])->toBe(0)
        ->and($payload['refund_due_minor'])->toBe(12_700);
});

it('a RÉSZLEGES helyesbítő adótartalma ARÁNYOSÍTVA jön, nem kulcsból', function () {
    $documentId = finalized_document();
    test()->documents->markPaid($documentId, 'pi_teszt');

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Részleges visszatérítés');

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
        test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részlet');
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
            test()->documents->credit($documentId, Money::of($amount, test()->huf), 'Részlet');
            $creditedTax += last_credit_event($documentId)['tax_minor'];
        }

        expect($creditedTax)->toBe($tax, $total.'/'.$tax.' — '.implode('+', $amounts));
    }
});

it('többet helyesbíteni, mint amennyi a bizonylaton áll, NEM lehet', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(12_701, test()->huf), 'Elírás'))
        ->toThrow(InvalidArgumentException::class, 'more than');

    // És két lépésben sem: a már helyesbített rész beszámít.
    test()->documents->credit($documentId, Money::of(12_000, test()->huf), 'Első részlet');

    expect(fn () => test()->documents->credit($documentId, Money::of(701, test()->huf), 'Második részlet'))
        ->toThrow(InvalidArgumentException::class, 'more than');
});

it('NULLA vagy negatív helyesbítő nem helyesbítő', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(0, test()->huf), 'Semmi'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => test()->documents->credit($documentId, Money::of(-100, test()->huf), 'Negatív'))
        ->toThrow(InvalidArgumentException::class);
});

it('MÁS DEVIZÁBAN helyesbíteni nem lehet', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(100, app(Currencies::class)->get('EUR')), 'Rossz deviza'))
        ->toThrow(InvalidArgumentException::class);
});

it('INDOK nélkül nem lehet helyesbíteni', function () {
    $documentId = finalized_document();

    expect(fn () => test()->documents->credit($documentId, Money::of(100, test()->huf), '   '))
        ->toThrow(InvalidArgumentException::class, 'reason');
});

it('PISZKOZATOT nem lehet helyesbíteni', function () {
    // Egy ki nem állított bizonylatot nincs mit helyesbíteni: az összegei még
    // mozognak. A helyesbítő egy MÁSIK bizonylat állítása arról, hogy az első
    // rosszat mondott — ha az első még nem mondott semmit, nincs mit.
    $documentId = test()->createBillingDocument(test()->tenant->id, 'HUF');

    expect(fn () => test()->documents->credit($documentId, Money::of(100, test()->huf), 'Korai'))
        ->toThrow(InvalidArgumentException::class, 'draft');
});

it('a helyesbítés AUDITBA kerül, indokkal együtt', function () {
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Reklamáció, 2026/114');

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

    $after = test()->documents->credit($documentId, Money::of(12_700, test()->huf), 'Teljes');

    expect($after->status)->toBe(DocumentStatus::Paid);
});

it('a helyesbített összeg a BIZONYLATON marad nyilvántartva', function () {
    // Enélkül a határellenőrzés nem tudna mit ellenőrizni, és a maradékból
    // arányosítás sem tudná, mennyi a maradék. Egy külön tábla ugyanezt
    // tudná — de a bizonylat a pénz alanya, és a futó összeg ott a helyén van.
    $documentId = finalized_document();

    test()->documents->credit($documentId, Money::of(5_000, test()->huf), 'Első');
    test()->documents->credit($documentId, Money::of(2_000, test()->huf), 'Második');

    $row = DB::table('billing_documents')->where('id', $documentId)->first();

    expect((int) $row->credited_total_minor)->toBe(7_000)
        ->and((int) $row->credited_tax_minor)->toBeGreaterThan(0);
});

it('a helyesbítő ESEMÉNYE a bizonylat saját pillanatát hordozza', function () {
    // Ugyanaz az indok, mint a `finalized`-nél: egy órákat késő relay nem
    // könyvelheti a pénteki helyesbítőt a hétfői árfolyamon.
    $documentId = finalized_document();

    Carbon::setTestNow(Carbon::parse('2026-04-11T16:30:00Z'));
    test()->documents->credit($documentId, Money::of(1_000, test()->huf), 'Késő');

    expect(last_credit_event()['occurred_at'])->toStartWith('2026-04-11T16:30:00');
});

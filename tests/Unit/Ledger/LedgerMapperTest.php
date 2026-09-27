<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\LedgerMapper;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;

/**
 * Specifikáció 14.3: esemény → könyvelési tétel, EGY helyen.
 *
 * A leképzés konfiguráció, nem kód — ugyanaz az érv, mint az adódöntési fánál:
 * a számlatükör könyvelői jóváhagyásra vár (#1), és egy jóváhagyott változás
 * telepítés legyen, ne kiadás. A motor annyit tud, hogy egy eseményből
 * összegszerepeket számol, és a szerepeket a táblázat szerint teszi számlákra.
 */
function mapper_event(string $name, array $payload): OutboxEvent
{
    return new OutboxEvent($name, $payload, '01930000-0000-7000-8000-000000000001', 'tenant-1');
}

function mapper(): LedgerMapper
{
    return new LedgerMapper;
}

it('a bizonylat véglegesítése vevőkövetelést, bevételt és ÁFÁ-t ír', function () {
    // Spec 14.3 első táblája: 127,00 EUR bruttó = 100,00 bevétel + 27,00 ÁFA.
    $draft = mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-1',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'EUR',
    ]));

    expect($draft)->not->toBeNull()
        ->and($draft->currency->code)->toBe('EUR')
        ->and($draft->isBalanced())->toBeTrue();

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['1200', 'D', 12_700],
        ['4100', 'C', 10_000],
        ['2100', 'C', 2_700],
    ]);
});

it('fordított adózásnál NINCS ÁFA-sor — nem nulla forintos', function () {
    // Egy nulla összegű sor azt állítaná, hogy volt ÁFA, csak éppen semennyi.
    // A fordított adózásnál nem volt.
    $draft = mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-2',
        'total_minor' => 10_000,
        'tax_minor' => 0,
        'currency' => 'EUR',
    ]));

    $accounts = collect($draft->lines)->pluck('accountCode')->all();

    expect($accounts)->toBe(['1200', '4100'])
        ->and($draft->isBalanced())->toBeTrue();
});

it('a sikeres fizetés a vevőkövetelést a PSP-követelésbe viszi', function () {
    $draft = mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-1',
        'amount_minor' => 12_700,
        'currency' => 'EUR',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    // A PSP díja itt NEM szerepel: a fizetés pillanatában nem ismert. A
    // szolgáltató a saját könyvelésén vonja le, és az a mozgás külön
    // eseményként érkezik — a kettő összege adja a spec 14.3 tábláját.
    expect($lines)->toBe([
        ['1100', 'D', 12_700],
        ['1200', 'C', 12_700],
    ]);
});

it('a PSP díja külön tétel, a PSP-követelés terhére', function () {
    $draft = mapper()->map(mapper_event('psp_fee.observed', [
        'payment_id' => 'p-1',
        'fee_minor' => 320,
        'currency' => 'EUR',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['5100', 'D', 320],
        ['1100', 'C', 320],
    ]);
});

it('a visszatérítés a bevételt NEM írja vissza — kötelezettséget old', function () {
    $draft = mapper()->map(mapper_event('payment.refunded', [
        'refund_id' => 'r-1',
        'amount_minor' => 5_000,
        'currency' => 'EUR',
        'state' => 'succeeded',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2400', 'D', 5_000],
        ['1100', 'C', 5_000],
    ]);
});

it('az elvesztett chargeback a KÖVETELÉST állítja vissza', function () {
    $draft = mapper()->map(mapper_event('dispute.lost', [
        'dispute_id' => 'd-1',
        'amount_minor' => 12_700,
        'currency' => 'EUR',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    // Nem visszatérítés: nem egyeztünk bele semmibe. A pénz kikerült a
    // PSP-egyenlegből, és a vevő megint tartozik — hogy behajtjuk-e vagy
    // leírjuk, az külön döntés, külön eseménnyel.
    expect($lines)->toBe([
        ['1200', 'D', 12_700],
        ['1100', 'C', 12_700],
    ]);
});

it('a token-vásárlás KÖTELEZETTSÉG a nettóig, az ÁFA a vásárláskor keletkezik', function () {
    // A fel nem használt token a vevő pénze, nem a miénk. Bevételként
    // elszámolva a mérleg minden eladott, de fel nem használt tokennel
    // hazudik. Egycélú utalvány (tulajdonosi döntés, 2026-09-26): az ÁFA a
    // vásárláskor fizetendő, tehát a kötelezettség csak a nettó.
    $draft = mapper()->map(mapper_event('token_package.purchased', [
        'package_id' => 'tp-1',
        'total_minor' => 63_500,
        'tax_minor' => 13_500,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['1200', 'D', 63_500],
        ['2300', 'C', 50_000],
        ['2100', 'C', 13_500],
    ]);
});

it('a token-vásárlás a régi, adó nélküli alakjában hangosan bukik', function () {
    // Egy `amount_minor`-t hordozó vásárlás az M6.4b előtti alak. Csendben
    // átugorva a vevőkövetelés és a kötelezettség hiányozna.
    mapper()->map(mapper_event('token_package.purchased', [
        'package_id' => 'tp-1',
        'amount_minor' => 50_000,
        'currency' => 'HUF',
    ]));
})->throws(UnmappedLedgerEvent::class, 'total');

it('a ledger_scope: token_package jelzésű bizonylat-esemény nem könyvel', function (string $event, array $payload) {
    // A token-bizonylat könyvelése a `token_package.*` eseményeké. Ha a
    // `billing_document.*` párja is könyvelne, a követelés kétszer állna, és a
    // bruttó egyszer bevételként, egyszer kötelezettségként.
    expect(mapper()->map(mapper_event($event, $payload + ['ledger_scope' => 'token_package', 'currency' => 'HUF'])))->toBeNull();
})->with([
    'finalized' => ['billing_document.finalized', ['total_minor' => 63_500, 'tax_minor' => 13_500]],
    'credited' => ['billing_document.credited', ['total_minor' => 63_500, 'tax_minor' => 13_500, 'receivable_relief_minor' => 63_500, 'refund_due_minor' => 0]],
    'voided' => ['billing_document.voided', ['total_minor' => 63_500, 'ledger_outstanding_minor' => 63_500, 'ledger_outstanding_tax_minor' => 13_500]],
]);

it('a kihagyásra nem felkészített leképzés ISMERETLEN hatókört nem könyvel el csendben', function (string $event, array $payload, string $scope) {
    // A leírás token-bizonylaton a nettót 5300-ra vinné, miközben a 2300-as
    // kötelezettség állva maradna — rossz tétel, ami egyensúlyban van. Ami a
    // hatókört nem ismeri, az megáll, nem könyvel és nem is hallgat.
    mapper()->map(mapper_event($event, $payload + ['ledger_scope' => $scope, 'currency' => 'HUF']));
})->with([
    'leírás token-bizonylaton' => ['billing_document.uncollectible', ['total_minor' => 63_500, 'tax_minor' => 13_500], 'token_package'],
    'ÁFA-visszafordítás token-bizonylaton' => ['billing_document.vat_reversed', ['tax_minor' => 13_500], 'token_package'],
    'ismeretlen hatókör véglegesítésen' => ['billing_document.finalized', ['total_minor' => 12_700, 'tax_minor' => 2_700], 'gift_card'],
])->throws(UnmappedLedgerEvent::class, 'ledger_scope');

it('a nem szöveges ledger_scope sem könyvel', function () {
    mapper()->map(mapper_event('billing_document.finalized', [
        'total_minor' => 12_700, 'tax_minor' => 2_700, 'ledger_scope' => ['token_package'], 'currency' => 'HUF',
    ]));
})->throws(UnmappedLedgerEvent::class, 'ledger_scope');

it('a token-bizonylat jóváírása a kötelezettséget fordítja vissza, nem a bevételt', function () {
    $draft = mapper()->map(mapper_event('token_package.credited', [
        'package_id' => 'tp-1',
        'total_minor' => 63_500,
        'tax_minor' => 13_500,
        'receivable_relief_minor' => 13_500,
        'refund_due_minor' => 50_000,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2300', 'D', 50_000],
        ['2100', 'D', 13_500],
        ['1200', 'C', 13_500],
        ['2400', 'C', 50_000],
    ]);
});

it('a token-bizonylat érvénytelenítése a még álló részt veszi vissza', function () {
    $draft = mapper()->map(mapper_event('token_package.voided', [
        'package_id' => 'tp-1',
        'ledger_outstanding_minor' => 63_500,
        'ledger_outstanding_tax_minor' => 13_500,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2300', 'D', 50_000],
        ['2100', 'D', 13_500],
        ['1200', 'C', 63_500],
    ]);
});

it('a token FOGYASZTÁSA teszi bevétellé', function () {
    $draft = mapper()->map(mapper_event('tokens.consumed', [
        'wallet_id' => 'w-1',
        'amount_minor' => 1_000,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2300', 'D', 1_000],
        ['4200', 'C', 1_000],
    ]);
});

it('a lejárt token is bevétel — a kötelezettség megszűnt', function () {
    $draft = mapper()->map(mapper_event('tokens.expired', [
        'wallet_id' => 'w-1',
        'amount_minor' => 2_000,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2300', 'D', 2_000],
        ['4200', 'C', 2_000],
    ]);
});

it('a behajthatatlan követelés leírása a NETTÓT viszi, a bevételt nem érinti', function () {
    // TULAJDONOSI DÖNTÉS, 2026-09-20 (HUMAN-QUEUE #1/b). Korábban ez a
    // leképzés `2100 tartozik` sorral fordította vissza az ÁFÁ-t — automatikusan,
    // a leírás pillanatában. Az Áfa tv. 77. § (7) szerint viszont a fizetendő
    // adó csökkentése FELTÉTELEKHEZ kötött, és azokat nem egy futás állapítja
    // meg, hanem ember. A visszafordítás ezért külön esemény lett
    // (`billing_document.vat_reversed`), amit a `ventpay:reverse-vat` bocsát ki.
    //
    // A DÖNTÉSNEK KÉT KIEGYENLÍTETT OLVASATA VOLT, és a tulajdonos választott:
    // a leírás a NETTÓT viszi ráfordításba, a követelés ÁFA-része pedig a
    // bizonylaton MARAD, amíg a visszafordítás ki nem vezeti. A másik olvasat
    // a bruttót vitte volna veszteségbe, és a visszafordítás vette volna ki
    // belőle az adót. A két végállapot AZONOS (1200 = 0, 2100 = 0, a nettó az
    // 5300-on); a köztes nem — és a tulajdonos indoka az, hogy egy követelés,
    // aminek az adóját még nem szereztük vissza, továbbra is követelés.
    $draft = mapper()->map(mapper_event('billing_document.uncollectible', [
        'billing_document_id' => 'bd-9',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['5300', 'D', 10_000],
        ['1200', 'C', 10_000],
    ]);
});

it('a leírás leképzése NEM nyúl a 2100-hoz — ez a #1/b döntés egész tartalma', function () {
    // Külön állítás, a sorrendtől és a soralakoktól függetlenül. A fenti teszt
    // egy átrendezéssel is zöld maradhatna; ez azt mondja ki, amit a döntés
    // mond: a fizetendő ÁFA számlája ezen az úton nem mozdul.
    $draft = mapper()->map(mapper_event('billing_document.uncollectible', [
        'billing_document_id' => 'bd-9',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    expect(collect($draft->lines)->pluck('accountCode')->all())->not->toContain('2100');
});

it('az ÁFA VISSZAFORDÍTÁSA az adót ÉS a maradék követelést vezeti ki', function () {
    // A #1/b döntés másik fele. Ez a tétel a leírás UTÁN keletkezik, amikor
    // valaki ellenőrizte az Áfa tv. 77. § (7) feltételeit: a fizetendő adó
    // csökken, és ugyanennyivel szűnik meg a követelés maradéka — az a rész,
    // amit a leírás szándékosan ott hagyott.
    //
    // Nem a `credited` sorait használja újra, pedig a 2100 mindkettőben
    // tartozik oldalon áll. A helyesbítő az adóALAPOT is visszaviszi (4100),
    // ez nem — a teljesítés megtörtént, az árbevétel marad.
    $draft = mapper()->map(mapper_event('billing_document.vat_reversed', [
        'billing_document_id' => 'bd-9',
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['2100', 'D', 2_700],
        ['1200', 'C', 2_700],
    ]);
});

it('a leírás ÉS a visszafordítás EGYÜTT vezeti ki a teljes követelést', function () {
    // A két tétel egy párt alkot, és külön-külön egyik sem mondja el, hogy a
    // bizonylat követelése megszűnt. Ez az állítás az, ami a tulajdonos
    // olvasatát a MÁSIKTÓL megkülönbözteti: a 1200 mindkét tételben szerepel,
    // és a kettő összege a bruttó.
    $writeOff = mapper()->map(mapper_event('billing_document.uncollectible', [
        'billing_document_id' => 'bd-9', 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF',
    ]));

    $reversal = mapper()->map(mapper_event('billing_document.vat_reversed', [
        'billing_document_id' => 'bd-9', 'tax_minor' => 2_700, 'currency' => 'HUF',
    ]));

    $receivable = 0;

    foreach ([...$writeOff->lines, ...$reversal->lines] as $line) {
        if ($line->accountCode === '1200') {
            $receivable += $line->isDebit ? $line->amount->amountMinor : -$line->amount->amountMinor;
        }
    }

    expect($receivable)->toBe(-12_700);
});

it('az ismeretlen eseményt nem találja ki, hanem átengedi', function () {
    // Nem minden domain esemény könyvelési esemény. Egy „nem tudom, mit
    // jelent" nem lehet tétel.
    expect(mapper()->map(mapper_event('subscription.created', ['subscription_id' => 's-1'])))
        ->toBeNull();
});

it('a hiányos payload MEGÁLL — nem könyvel nullát', function () {
    // Egy hiányzó összeg nullaként olvasva kiegyenlített, értelmetlen tételt
    // ad: a mérleg stimmel, az állítás hamis.
    expect(fn () => mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-3',
        'currency' => 'EUR',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a NULL összeg nem nulla — megáll', function () {
    // A `array_key_exists` igaz nullra is, a `(int) null` nulla, a nulla sort
    // pedig a mapper eldobja. Az eredmény egy KIEGYENLÍTETT tétel, ami azt
    // állítja, hogy fordított adózású ügylet volt: a bevétel 2 700-zal túl,
    // a fizetendő ÁFA sehol. Semmi nem áll meg, semmi nem naplózódik.
    expect(fn () => mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-null',
        'total_minor' => 12_700,
        'tax_minor' => null,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a TÖRT összeg sem csúszik át csonkolva', function () {
    // A payload JSON-on megy át: egy upstream float törtként jön vissza, és
    // egészre mosva a ledger fillérekkel téved — hangtalanul. Az első tiltás
    // nem csak a tárolásra vonatkozik.
    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-float',
        'amount_minor' => 12_700.99,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a SZÖVEGES összeget sem értelmezi', function () {
    // (int) "12 700" === 12.
    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-string',
        'amount_minor' => '12 700',
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a használhatatlan IDŐPONT sem csúszik át „mostra”', function () {
    // A `??` csak nullra esik át: egy int timestamp `occurred_at` az
    // is_string-en bukna, és a metódus csendben a mai napra esne vissza —
    // eldobva a relay saját időbélyegét is. Ugyanaz a hibaosztály, mint a
    // nullaként olvasott összeg.
    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-ts',
        'amount_minor' => 100,
        'currency' => 'HUF',
        'occurred_at' => 1_767_225_600,
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a teljesen NULLA összegű esemény nem tétel, hanem semmi', function () {
    // Száz százalékos kupon: a bizonylat valós, könyvelni rajta nincs mit. A
    // „legalább két sor" kivétel ilyenkor a relay holtleveléig jutna, egy
    // üzenettel, ami nem arról szól, ami történt.
    expect(mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-zero',
        'total_minor' => 0,
        'tax_minor' => 0,
        'currency' => 'HUF',
    ])))->toBeNull();
});

it('a KIFIZETETLEN bizonylat jóváírása a KÖVETELÉST vezeti ki', function () {
    // Nem visszatérítési kötelezettséget keletkeztet: a vevő nem fizetett, nem
    // tartozunk neki semmivel. Ugyanazzal a leképzéssel a mérleg felfúvódik —
    // a vevő tartozik nekünk 12 700-zal ÉS mi tartozunk neki 12 700-zal.
    $draft = mapper()->map(mapper_event('billing_document.credited', [
        'receivable_relief_minor' => 12_700,
        'refund_due_minor' => 0,
        'billing_document_id' => 'bd-u',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['4100', 'D', 10_000],
        ['2100', 'D', 2_700],
        ['1200', 'C', 12_700],
    ]);
});

it('a KIFIZETETT bizonylat jóváírása viszont kötelezettséget keletkeztet', function () {
    $draft = mapper()->map(mapper_event('billing_document.credited', [
        'billing_document_id' => 'bd-p',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'receivable_relief_minor' => 0,
        'refund_due_minor' => 12_700,
        'currency' => 'HUF',
    ]));

    expect(collect($draft->lines)->pluck('accountCode')->all())->toBe(['4100', '2100', '2400']);
});

it('a RÉSZBEN fizetett bizonylat mindkét ellensort megkapja', function () {
    // A „fizetett-e" nem eldöntendő kérdés, hanem összeg. Fix sorpárral
    // bármelyik irányba tévednénk: vagy megszűnt követelést mutatnánk, vagy
    // soha be nem folyt pénzre vallanánk tartozást.
    $draft = mapper()->map(mapper_event('billing_document.credited', [
        'billing_document_id' => 'bd-part',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'receivable_relief_minor' => 7_700,
        'refund_due_minor' => 5_000,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['4100', 'D', 10_000],
        ['2100', 'D', 2_700],
        ['1200', 'C', 7_700],
        ['2400', 'C', 5_000],
    ]);
});

it('a ROSSZ bontást a kiegyenlítettség fogja meg', function () {
    // Ez az, amit a kétágas változat nem tudott: ha a kibocsátó rosszul osztja
    // meg a két ellensort, a tétel nem egyenlít ki, és a mapper megáll.
    expect(fn () => mapper()->map(mapper_event('billing_document.credited', [
        'billing_document_id' => 'bd-bad',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'receivable_relief_minor' => 7_700,
        'refund_due_minor' => 4_000,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class, 'balance');
});

it('a hiányos LEKÉPZÉS nem TypeError — megnevezett hiba', function () {
    // Az eseménynév a konfiguráció pont-útjába megy: egy `tokens` nevű esemény
    // részleges ágat kapna vissza, és a hiányzó `lines` kulcs típushibát adna
    // ott, ahol egy megnevezett elutasítás kell.
    config()->set('ventpay.ledger.mappings.payment.succeeded', ['description' => 'Csonka']);

    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-broken',
        'amount_minor' => 100,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a HIÁNYZÓ devizát nem pótolja forinttal', function () {
    // Kézenfekvő alapértelmezés, és pont ezért veszélyes: egy deviza nélkül
    // érkező esemény forintként könyvelve két-háromszázszoros összeget tenne a
    // mérlegbe, kiegyenlítetten.
    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-9',
        'amount_minor' => 12_700,
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('az ismeretlen devizát sem találja ki', function () {
    expect(fn () => mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-2',
        'amount_minor' => 100,
        'currency' => 'XXX',
    ])))->toThrow(UnmappedLedgerEvent::class);
});

it('a leképzés KONFIGURÁCIÓ — a táblázat cseréje más számlákat ad', function () {
    // Ha a könyvelő azt mondja, hogy az előfizetési bevétel nem 4100, az
    // telepítés, nem kiadás.
    config()->set('ventpay.ledger.mappings.billing_document.finalized', [
        'description' => 'Teszt',
        'lines' => [
            ['account' => '1200', 'side' => 'debit', 'amount' => 'total'],
            ['account' => '4300', 'side' => 'credit', 'amount' => 'total'],
        ],
    ]);

    $draft = mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-4',
        'total_minor' => 1_000,
        'tax_minor' => 0,
        'currency' => 'HUF',
    ]));

    expect(collect($draft->lines)->pluck('accountCode')->all())->toBe(['1200', '4300']);
});

it('a kiegyenlítetlen leképzést a mapper visszautasítja', function () {
    // Egy elgépelt konfiguráció nem juthat el az adatbázis triggeréig: ott a
    // hibaüzenet egy constraint neve, itt az, hogy MELYIK leképzés rossz.
    config()->set('ventpay.ledger.mappings.billing_document.finalized', [
        'description' => 'Rossz',
        'lines' => [
            ['account' => '1200', 'side' => 'debit', 'amount' => 'total'],
            ['account' => '4100', 'side' => 'credit', 'amount' => 'net'],
        ],
    ]);

    expect(fn () => mapper()->map(mapper_event('billing_document.finalized', [
        'billing_document_id' => 'bd-5',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class, 'balance');
});

it('a HUF kitevője nulla marad a tételben is', function () {
    $draft = mapper()->map(mapper_event('payment.succeeded', [
        'payment_id' => 'p-3',
        'amount_minor' => 31_000,
        'currency' => 'HUF',
    ]));

    expect($draft->currency)->toEqual(new Currency('HUF', 0))
        ->and($draft->lines[0]->amount->amountMinor)->toBe(31_000);
});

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

it('a jóváíró bizonylat a bevételt és az ÁFÁ-t fordítja vissza', function () {
    $draft = mapper()->map(mapper_event('billing_document.credited', [
        'billing_document_id' => 'bd-6',
        'total_minor' => 5_000,
        'tax_minor' => 1_063,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    // A kifizetés külön mozgás: a visszatérítésbe beleegyezni és kifizetni
    // két különböző nap.
    expect($lines)->toBe([
        ['4100', 'D', 3_937],
        ['2100', 'D', 1_063],
        ['2400', 'C', 5_000],
    ]);
});

it('a token-vásárlás KÖTELEZETTSÉG, nem bevétel', function () {
    // A fel nem használt token a vevő pénze, nem a miénk. Bevételként
    // elszámolva a mérleg minden eladott, de fel nem használt tokennel
    // hazudik.
    $draft = mapper()->map(mapper_event('token_package.purchased', [
        'package_id' => 'tp-1',
        'amount_minor' => 50_000,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    expect($lines)->toBe([
        ['1200', 'D', 50_000],
        ['2300', 'C', 50_000],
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

it('a behajthatatlan követelés leírása a bevételt nem érinti', function () {
    $draft = mapper()->map(mapper_event('billing_document.uncollectible', [
        'billing_document_id' => 'bd-9',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    $lines = collect($draft->lines)->map(fn ($line): array => [
        $line->accountCode, $line->isDebit ? 'D' : 'C', $line->amount->amountMinor,
    ])->all();

    // Az ÁFA visszafordul, a követelés kikerül, a különbözet ráfordítás.
    expect($lines)->toBe([
        ['2100', 'D', 2_700],
        ['5300', 'D', 10_000],
        ['1200', 'C', 12_700],
    ]);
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

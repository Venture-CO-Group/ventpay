<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 14.3: a leképzést az outbox relay hívja, idempotensen.
 *
 * Az idempotencia itt nem kényelem. A relay legalább egyszer kézbesít, az
 * ötödik tiltás szerint pedig ledger sort törölni nem lehet — vagyis a kétszer
 * megírt tételt nem lehet utólag eltüntetni. Egyszer megírhatónak kell lennie,
 * és ez csak az adatbázisban lehet igaz.
 */
beforeEach(function () {
    // A véglegesítés eseményére az Invoicing is figyel, és sorba tesz egy
    // kiállítást. Itt a LEDGER a kérdés: ha a számlázási munka is lefutna, egy
    // Invoicing-hiba ledger-hibaként jelentkezne — és pont ez történt, amikor
    // ez a teszt először piros lett.
    Queue::fake();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    app()->instance(Fx::class, new class implements Fx
    {
        public function convert(Money $amount, Currency $into, string $onDate): FxConversion
        {
            return new FxConversion(
                amount: Money::of((int) round($amount->amountMinor * 3.9), $into),
                askedFor: $onDate,
                rates: [new AppliedRate('01930000-0000-7000-8000-0000000000aa', $amount->currency->code, '390', 1, '2026-05-01')],
            );
        }
    });
});

function ledger_event(string $name, array $payload, ?string $id = null): OutboxEvent
{
    return new OutboxEvent($name, $payload, $id ?? (string) Str::uuid(), test()->tenant->id);
}

it('a véglegesített bizonylat tételt ír a ledgerbe', function () {
    Event::dispatch(ledger_event('billing_document.finalized', [
        'billing_document_id' => 'bd-1',
        'total_minor' => 12_700,
        'tax_minor' => 2_700,
        'currency' => 'HUF',
    ]));

    $entry = DB::table('journal_entries')->first();

    expect($entry)->not->toBeNull()
        ->and((int) $entry->total_minor)->toBe(12_700);

    $lines = DB::table('journal_lines')->orderBy('line_number')
        ->get()
        ->map(fn ($line): array => [$line->account_code, (int) $line->debit_minor, (int) $line->credit_minor])
        ->all();

    expect($lines)->toBe([
        ['1200', 12_700, 0],
        ['4100', 0, 10_000],
        ['2100', 0, 2_700],
    ]);
});

it('UGYANAZT az eseményt kétszer nem könyveli el', function () {
    $event = ledger_event('billing_document.finalized', [
        'billing_document_id' => 'bd-2',
        'total_minor' => 1_000,
        'tax_minor' => 0,
        'currency' => 'HUF',
    ]);

    Event::dispatch($event);
    Event::dispatch($event);

    expect(DB::table('journal_entries')->count())->toBe(1);
});

it('a nem könyvelendő esemény nem hagy nyomot', function () {
    Event::dispatch(ledger_event('subscription.created', ['subscription_id' => 's-1']));

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('a devizás tétel forintosítva és a jegyzésre hivatkozva rögzül', function () {
    Event::dispatch(ledger_event('payment.succeeded', [
        'payment_id' => 'p-1',
        'amount_minor' => 12_700,
        'currency' => 'EUR',
    ]));

    $entry = DB::table('journal_entries')->first();

    expect($entry->currency)->toBe('EUR')
        ->and($entry->fx_rate_id)->toBe('01930000-0000-7000-8000-0000000000aa')
        ->and((string) $entry->fx_quote_date)->toContain('2026-05-01');

    $huf = DB::table('journal_lines')->pluck('huf_amount_minor')->map(fn ($v): int => (int) $v)->all();

    expect($huf)->toBe([49_530, 49_530]);
});

it('az esemény azonosítója a soron marad — visszakereshető', function () {
    $id = (string) Str::uuid();

    Event::dispatch(ledger_event('payment.succeeded', [
        'payment_id' => 'p-2',
        'amount_minor' => 500,
        'currency' => 'HUF',
    ], $id));

    expect(DB::table('journal_entries')->value('source_event_id'))->toBe($id);
});

it('a forintos tétel jegyzés nélkül is elfogadott — nem volt mit konvertálni', function () {
    Event::dispatch(ledger_event('payment.succeeded', [
        'payment_id' => 'p-3',
        'amount_minor' => 500,
        'currency' => 'HUF',
    ]));

    expect(DB::table('journal_entries')->value('fx_rate_id'))->toBeNull();
});

it('a hibás leképzés MEGÁLL — a relay újrapróbálja, nem hallgat', function () {
    // A relay minden listener-hibát elkap és újrapróbál; ami nem mehet, az a
    // csendes átlépés: egy könyveletlen fizetés a hónap végén hiányzó bevétel.
    config()->set('ventpay.ledger.mappings.payment.succeeded', [
        'description' => 'Rossz',
        'lines' => [
            ['account' => '1100', 'side' => 'debit', 'amount' => 'amount'],
            ['account' => '1200', 'side' => 'credit', 'amount' => 'tax'],
        ],
    ]);

    expect(fn () => Event::dispatch(ledger_event('payment.succeeded', [
        'payment_id' => 'p-4',
        'amount_minor' => 500,
        'currency' => 'HUF',
    ])))->toThrow(UnmappedLedgerEvent::class);

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('bérlő nélküli esemény nem könyvelődik', function () {
    // A ledger sor bérlőhöz tartozik. Bérlő nélkül nincs hova írni, és a
    // „legutóbbi bérlő" a legrosszabb válasz.
    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'payment_id' => 'p-5',
        'amount_minor' => 500,
        'currency' => 'HUF',
    ], (string) Str::uuid(), null));

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('a szolgáltatás közvetlenül is hívható, és ugyanazt teszi', function () {
    $posted = app(PostLedgerEntries::class)->handle(ledger_event('psp_fee.observed', [
        'payment_id' => 'p-6',
        'fee_minor' => 320,
        'currency' => 'HUF',
    ]));

    expect($posted)->not->toBeNull()
        ->and((int) DB::table('journal_lines')->where('account_code', '5100')->value('debit_minor'))->toBe(320);
});

it('a relay által közzétett esemény a SAJÁT idejében könyvelődik', function () {
    // Egy kimaradás után a relay pénteki eseményeket publikál hétfőn. Ha a
    // könyvelés napja a „most" lenne, a pénteki devizás fizetés hétfői
    // árfolyamon könyvelődne — és az fx_quote_date hétfőt idézne.
    $event = new OutboxEvent(
        name: 'payment.succeeded',
        payload: ['payment_id' => 'p-late', 'amount_minor' => 12_700, 'currency' => 'EUR'],
        id: (string) Str::uuid(),
        tenantId: $this->tenant->id,
        occurredAt: '2026-05-01T10:00:00+00:00',
    );

    app(PostLedgerEntries::class)->handle($event);

    expect((string) DB::table('journal_entries')->value('occurred_at'))->toContain('2026-05-01');
});

it('MÁS bérlő eseményét nem könyveli a bekötött bérlő könyvébe', function () {
    // A runFor átállítja a session-változót, tehát az RLS ezt átengedné: a
    // sor a másik bérlő könyvébe kerülne, és semmi nem szólna.
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    expect(fn () => app(PostLedgerEntries::class)->handle(new OutboxEvent(
        name: 'payment.succeeded',
        payload: ['payment_id' => 'p-x', 'amount_minor' => 100, 'currency' => 'HUF'],
        id: (string) Str::uuid(),
        tenantId: $beta->id,
    )))->toThrow(RuntimeException::class);

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('egy tétel EGY jegyzést idézhet — kettőt nem', function () {
    // A könyvelési deviza a forint, és minden jegyzés ellene szól, tehát egy
    // konverzió egy jegyzést használ. Kettő pivotot jelentene, amit ez a séma
    // nem tud idézni — és az elsőt egyedül rögzítve teljes hivatkozásnak
    // látszana valami másra.
    $draft = new JournalEntryDraft('Teszt', new Currency('EUR', 2), [
        JournalLineDraft::debit('1200', Money::of(100, new Currency('EUR', 2)), Money::of(39_000, new Currency('HUF', 0))),
        JournalLineDraft::credit('4100', Money::of(100, new Currency('EUR', 2)), Money::of(39_000, new Currency('HUF', 0))),
    ]);

    expect(fn () => app(LedgerPoster::class)->postForEvent($draft, (string) Str::uuid(), ['rate-1', 'rate-2']))
        ->toThrow(RuntimeException::class);
});

/*
 * Amit ez a fájl NEM fed le, és miért.
 *
 * A `postForEvent` elkapja a `UniqueConstraintViolationException`-t, majd
 * visszaolvassa, hogy tényleg a forrásesemény indexe sértett-e — ha nem, tovább
 * dob. A „nem az" ág teszteléséhez egy MÁSIK egyedi kényszert kellene
 * megsérteni a `journal_entries`-en, amihez a teszten belül kellene indexet
 * létrehozni az owner-kapcsolaton. Az a DDL a teszt tranzakcióján kívül
 * commitálódna, tehát egy megszakadt futás után ott maradna, és a többi
 * ledger-teszt ismétlődő leírásain elhasalna. Egy törékeny teszt, ami képes
 * megmérgezni a sémát, rosszabb, mint egy kimondottan fedetlen ág.
 */
it('a könyvelési nap a BÉRLŐ napja, nem az UTC-é', function () {
    // Budapesten 2027. január 1. 00:30 — UTC-ben még december 31. Ha a
    // konverzió napja az UTC-s dátum lenne, egy előző évi árfolyamot keresne:
    // itt olyat, ami nem is létezik.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);
    app()->forgetInstance(Fx::class);

    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(),
        'currency' => 'EUR',
        'unit' => 1,
        'rate' => '400',
        // CSAK az újévi jegyzés létezik.
        'quote_date' => '2027-01-01',
        'source' => 'mnb',
        'fetched_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    app(PostLedgerEntries::class)->handle(new OutboxEvent(
        name: 'payment.succeeded',
        payload: ['payment_id' => 'p-tz', 'amount_minor' => 10_000, 'currency' => 'EUR'],
        id: (string) Str::uuid(),
        tenantId: $this->tenant->id,
        // UTC-ben megadva, ahogy a relay is adja (a sor `created_at`-je). Ha
        // a pillanat már a bérlő zónájában érkezne, a hiba nem látszana: a
        // formázás abban a zónában amúgy is a helyes napot adná.
        occurredAt: '2026-12-31T23:30:00+00:00',
    ));

    expect((string) DB::table('journal_entries')->value('fx_quote_date'))->toContain('2027-01-01')
        ->and((int) DB::table('journal_lines')->value('huf_amount_minor'))->toBe(40_000);
});

it('MÁS egyedi kényszer sérülését NEM nyeli le „már elkönyvelve” címén', function () {
    // A reviewer adta a tesztutat, DDL nélkül: a MÁSODIK könyvelés ugyanazt a
    // tétel-azonosítót kapja, mint az első, de MÁS forráseseménnyel. Ilyenkor
    // az elsődleges kulcs sérül, nem a forrásesemény-index — és ha az elkapás
    // nem nézné meg, melyik, a relay publikáltnak jelölné az eseményt, miközben
    // tétel nem keletkezett. Egy hiányzó bevételi sor, amiről semmi nem szól.
    $draft = fn (): JournalEntryDraft => new JournalEntryDraft('Teszt', new Currency('HUF', 0), [
        JournalLineDraft::debit('1200', Money::of(100, new Currency('HUF', 0)), Money::of(100, new Currency('HUF', 0))),
        JournalLineDraft::credit('4100', Money::of(100, new Currency('HUF', 0)), Money::of(100, new Currency('HUF', 0))),
    ]);

    app(LedgerPoster::class)->postForEvent($draft(), (string) Str::uuid());

    $existingEntryId = (string) DB::table('journal_entries')->value('id');

    // Minden azonosító ugyanaz lesz: a tétel beszúrása így a saját
    // elsődleges kulcsán akad el, még a sorok előtt.
    Str::createUuidsUsing(fn () => Uuid::fromString($existingEntryId));

    try {
        expect(fn () => app(LedgerPoster::class)->postForEvent($draft(), (string) Str::uuid()))
            ->toThrow(UniqueConstraintViolationException::class);
    } finally {
        Str::createUuidsNormally();
    }
});

<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\AppliedRate;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Fx\Domain\FxConversion;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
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
    $this->context->bind($this->tenant->id);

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

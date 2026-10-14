<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\VoidEvent;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\PublishedPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Az érvénytelenítés visszafordítja, amit a véglegesítés lekönyvelt.
 *
 * A PR #46 reviewere találta: a `billing_document.voided` eseménynek nem
 * volt leképzése, és a leképező a leképzés nélküli eseményt csendben
 * átugorja — pedig érvényteleníteni csak NYITOTT, már lekönyvelt bizonylatot
 * lehet. A provizórikus ledger így már ma felülbecsülte a követelést, az
 * árbevételt és az ÁFÁ-t (a `LEDGER_AUTHORITATIVE` nem állítja meg a
 * könyvelést, csak provizórikusnak jelöli).
 */
beforeEach(function () {
    Queue::fake();

    $this->tenant = Tenant::create(['slug' => 'void-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->huf = app(Currencies::class)->get('HUF');

    // Egy véglegesített, 16 510 Ft-os bizonylat (13 000 nettó + 3 510 ÁFA),
    // a valódi `finalize()` úton.
    $this->finalized = function (): string {
        $id = $this->createBillingDocument($this->tenant->id, 'HUF', withTaxDetermination: true);
        $document = DB::table('billing_documents')->where('id', $id)->first();

        DB::table('billing_document_lines')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $id,
            'line_number' => 1, 'kind' => 'subscription', 'quantity' => 1,
            'unit_amount_minor' => 13_000, 'amount_minor' => 13_000, 'currency' => 'HUF',
            'tax_amount_minor' => 3_510, 'period_start' => $document->period_start,
            'period_end' => $document->period_end, 'tax_point_at' => $document->period_start,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('billing_documents')->where('id', $id)->update([
            'subtotal_minor' => 13_000, 'tax_minor' => 3_510, 'total_minor' => 16_510,
        ]);

        app(BillingDocuments::class)->finalize($id);

        return $id;
    };

    // Az outbox-sor, ahogy a relay átadná.
    $this->eventFor = function (string $name, string $documentId): OutboxEvent {
        $row = DB::table('outbox_events')->where('name', $name)
            ->whereRaw("payload->>'billing_document_id' = ?", [$documentId])->first();

        return new OutboxEvent($row->name, json_decode($row->payload, true), $row->id, $row->tenant_id);
    };

    // Amit a relay tesz egy eseménnyel: lekönyveli ÉS publikáltnak jelöli.
    // A visszajátszás a publikálatlan véglegesítést „le nem könyvelt"-nek
    // veszi — jogosan —, tehát a tesztnek mindkettőt utánoznia kell.
    $this->relay = function (string $name, string $documentId): void {
        app(PostLedgerEntries::class)->handle(($this->eventFor)($name, $documentId));
        DB::table('outbox_events')->where('name', $name)
            ->whereRaw("payload->>'billing_document_id' = ?", [$documentId])
            ->update(['published_at' => now()]);
    };

    // Egy számla egyenlege a ledgerben, tartozik mínusz követel.
    $this->balance = fn (string $account): int => (int) DB::table('journal_lines')
        ->where('account_code', $account)->sum(DB::raw('debit_minor - credit_minor'));
});

it('az érvénytelenítés eseménye a FENNÁLLÓT viszi, és a publikált végösszeg változatlan', function () {
    $id = ($this->finalized)();
    app(BillingDocuments::class)->credit($id, Money::of(5_000, $this->huf), 'teszt', 'c-'.Str::random(8));
    app(BillingDocuments::class)->void($id, 'teszt');

    $event = ($this->eventFor)('billing_document.voided', $id);

    expect($event->payload['total_minor'])->toBe(16_510)       // a /v1 webhook: a bizonylat végösszege
        ->and($event->payload['ledger_outstanding_minor'])->toBe(11_510)
        ->and($event->payload['ledger_outstanding_tax_minor'])->toBe(3_510 - (int) DB::table('billing_documents')->where('id', $id)->value('credited_tax_minor'))
        // Determinisztikus azonosító: egy bizonylat egyszer érvényteleníthető,
        // és a visszajátszás ugyanezzel az azonosítóval könyvel — a kettő nem
        // könyvelhet kétszer.
        ->and($event->id)->toBe(VoidEvent::idFor($id));
});

it('a lekönyvelt érvénytelenítés után a bizonylat számlái NULLÁN állnak', function () {
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);

    app(BillingDocuments::class)->void($id, 'teszt');
    app(PostLedgerEntries::class)->handle(($this->eventFor)('billing_document.voided', $id));

    expect(($this->balance)('1200'))->toBe(0)
        ->and(($this->balance)('4100'))->toBe(0)
        ->and(($this->balance)('2100'))->toBe(0);
});

it('helyesbítő után érvénytelenítve sem vezet ki semmit kétszer', function () {
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);
    app(BillingDocuments::class)->credit($id, Money::of(5_000, $this->huf), 'teszt', 'c-'.Str::random(8));
    app(PostLedgerEntries::class)->handle(($this->eventFor)('billing_document.credited', $id));

    app(BillingDocuments::class)->void($id, 'teszt');
    app(PostLedgerEntries::class)->handle(($this->eventFor)('billing_document.voided', $id));

    expect(($this->balance)('1200'))->toBe(0)
        ->and(($this->balance)('4100'))->toBe(0)
        ->and(($this->balance)('2100'))->toBe(0);
});

it('a RÉGI formátumú esemény (fennálló nélkül) HANGOSAN bukik, nem csendben', function () {
    // Egy a javítás előtt kiadott, még továbbítatlan esemény: nincs benne
    // `outstanding_minor`. Csendben lekönyvelni nem lehet (nem tudni, mennyit),
    // csendben átugrani sem (az volt az eredeti hiba). Hangosan bukik, a relay
    // dead-letterbe teszi, és a visszajátszás könyveli le.
    expect(fn () => app(PostLedgerEntries::class)->handle(new OutboxEvent(
        'billing_document.voided',
        ['billing_document_id' => (string) Str::uuid(), 'total_minor' => 12_700, 'currency' => 'HUF'],
        (string) Str::uuid(),
        $this->tenant->id,
    )))->toThrow(UnmappedLedgerEvent::class);
});

it('a VISSZAJÁTSZÁS a könyveletlen érvénytelenítést egyszer könyveli le — és másodszor semmit', function () {
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);
    // Érvénytelenítve, de a voided esemény NEM került a ledgerbe — ahogy a
    // javítás előtt minden érvénytelenítéssel történt.
    app(BillingDocuments::class)->void($id, 'teszt');

    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();
    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();

    // És ha a relay most mégis átadná az eredeti eseményt: ugyanaz az
    // azonosító, tehát nem könyvel újra.
    app(PostLedgerEntries::class)->handle(($this->eventFor)('billing_document.voided', $id));

    expect(DB::table('journal_entries')->where('description', 'Billing document voided')->count())->toBe(1)
        ->and(DB::table('journal_entries')->where('source_event_id', VoidEvent::idFor($id))->count())->toBe(1)
        ->and(($this->balance)('1200'))->toBe(0);
});

it('a teljesen jóváírt bizonylatnál nincs mit visszafordítani — az érvénytelenítése el sem indul', function () {
    // HUMAN-QUEUE #65 előtt a teljesen jóváírt bizonylat `open` maradt, és
    // érvényteleníthető volt; a visszafordításnak nem maradt mit mozgatnia.
    // Most `credited` végállapotban van, tehát a void már az állapotnál
    // megáll — és továbbra sem keletkezik visszafordító tétel.
    $id = ($this->finalized)();
    app(BillingDocuments::class)->credit($id, Money::of(16_510, $this->huf), 'teljes', 'c-'.Str::random(8));

    expect(fn () => app(BillingDocuments::class)->void($id, 'teszt'))
        ->toThrow(InvalidArgumentException::class, 'is credited');

    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();

    expect(DB::table('journal_entries')->where('description', 'Billing document voided')->count())->toBe(0);
});

/**
 * A HUMAN-QUEUE #65 előtti állapot: nyitott bizonylat, amit helyesbítők
 * teljesen kivezettek. A migráció ezeket nem írja át, tehát a régi ágnak
 * továbbra is dolgoznia kell rajtuk.
 */
it('a RÉGI, nyitva maradt teljesen jóváírt bizonylat érvénytelenítésénél nincs mit visszafordítani', function () {
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);
    DB::table('billing_documents')->where('id', $id)->update([
        'credited_total_minor' => DB::raw('total_minor'),
        'credited_tax_minor' => DB::raw('tax_minor'),
    ]);
    app(BillingDocuments::class)->void($id, 'teszt');

    $posted = app(PostLedgerEntries::class)->handle(($this->eventFor)('billing_document.voided', $id));
    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();

    expect($posted)->toBeNull()
        ->and(DB::table('journal_entries')->where('description', 'Billing document voided')->count())->toBe(0);
});

it('az outbox a megadott azonosítót használja — a véglegesítés és az érvénytelenítés determinisztikusat (HUMAN-QUEUE #70)', function () {
    $id = ($this->finalized)();
    app(BillingDocuments::class)->void($id, 'teszt');

    $finalizedIds = DB::table('outbox_events')->where('name', 'billing_document.finalized')->pluck('id')->all();

    expect(DB::table('outbox_events')->where('id', VoidEvent::idFor($id))->exists())->toBeTrue()
        ->and($finalizedIds)->toBe([FinalizedEvent::idFor($id)]);
});

it('a visszajátszás az érvénytelenítés NAPJÁRA könyvel, nem a mai napra', function () {
    // Az IDŐSZAK az érvénytelenítéshez tartozik: egy „ma" dátumú
    // visszafordítás egy korábbi hónap hibáját egy későbbi hónapban javítaná.
    //
    // Az ÁRFOLYAM viszont NEM — ezt a komment első alakja tévesen állította,
    // és a review mérte meg: devizás bizonylatnál az érvénytelenítés napjának
    // árfolyama forint-maradványt hagy. Az átváltás az eredeti véglegesítés
    // jegyzése (`ledger_fx_as_of`); ezt a 18-as aranyminta méri.
    // Through the clock, not an update: a trigger rightly refuses to rewrite
    // `voided_at` on a document that is already void.
    $this->travelTo('2026-08-10 09:00:00');
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);
    $this->travelTo('2026-08-14 10:00:00');
    app(BillingDocuments::class)->void($id, 'teszt');

    $this->travelTo('2026-09-24 12:00:00');
    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();

    $entry = DB::table('journal_entries')->where('source_event_id', VoidEvent::idFor($id))->first();

    expect(substr((string) $entry->occurred_at, 0, 10))->toBe('2026-08-14');
});

it('a webhook NEM viszi ki a ledger belső mezőit', function () {
    // A publikált payload TILTÓlista, nem engedélylista — az első alak ezt
    // félreolvasta, és a belső mezők kimentek a /v1 webhookon.
    $id = ($this->finalized)();
    app(BillingDocuments::class)->void($id, 'teszt');

    $published = app(PublishedPayload::class)->of('billing_document.voided', ($this->eventFor)('billing_document.voided', $id)->payload);

    // `source` (M6.4b) a szándékos, publikált bővítés: a fogyasztó ebből
    // tudja, hogy előfizetéses vagy token-bizonylat — a `ledger_*` továbbra
    // sem megy ki.
    expect(array_keys($published))->toEqualCanonicalizing(
        ['billing_document_id', 'source', 'subscription_id', 'reason', 'total_minor', 'currency']
    );
});

it('a visszajátszás LEZÁRT hónapba nem könyvel — az első nyitottba teszi, az eredeti dátummal (HUMAN-QUEUE #70)', function () {
    // Az első alak leírása ezt ígérte, és nem tette: a naplón nincs
    // időszakzár, a poster nem nézi az `accounting_periods`-t. A review
    // lezárt augusztus mellett „0 refused"-ot és egy augusztusi tételt mért.
    $this->travelTo('2026-08-10 09:00:00');
    $id = ($this->finalized)();
    ($this->relay)('billing_document.finalized', $id);
    $this->travelTo('2026-08-14 10:00:00');
    app(BillingDocuments::class)->void($id, 'teszt');
    $this->travelTo('2026-09-24 12:00:00');

    DB::table('accounting_periods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => 2026, 'month' => 8,
        'closed_at' => now(), 'closed_by' => 'sso-anna', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('ventpay:ledger-backfill-voids')->assertSuccessful();

    $entry = DB::table('journal_entries')->where('source_event_id', VoidEvent::idFor($id))->first();

    // Szeptember eleje Budapesten, és a nyomban augusztus 14.
    expect($entry)->not->toBeNull()
        ->and(Carbon::parse((string) $entry->occurred_at)->equalTo(Carbon::parse('2026-08-31T22:00:00Z')))->toBeTrue()
        ->and($entry->booked_late_from)->not->toBeNull();
});

it('a visszajátszás nem könyvel, ha a véglegesítés dead-letterben van', function () {
    // Különben a visszafordítás egy soha le nem könyvelt véglegesítést
    // „fordítana vissza": negatív követelés, negatív ÁFA.
    $id = ($this->finalized)();
    app(BillingDocuments::class)->void($id, 'teszt');
    DB::table('outbox_events')->where('name', 'billing_document.finalized')
        ->whereRaw("payload->>'billing_document_id' = ?", [$id])
        ->update(['dead_lettered_at' => now()]);

    $this->artisan('ventpay:ledger-backfill-voids')->assertFailed();

    expect(DB::table('journal_entries')->where('source_event_id', VoidEvent::idFor($id))->exists())->toBeFalse();
});

it('a visszajátszás akkor sem könyvel, ha a véglegesítés még ÚJRAPRÓBÁLKOZIK', function () {
    // A review mérte: egy egyszer elbukott, még nem dead-letterelt
    // véglegesítés mellett a visszafordítás lekönyvelődött, 0-s kilépéssel —
    // és ha a véglegesítés később dead-letterbe megy, a negatív követelés
    // ott marad. Ami nincs publikálva, az nincs lekönyvelve.
    $id = ($this->finalized)();
    app(BillingDocuments::class)->void($id, 'teszt');
    DB::table('outbox_events')->where('name', 'billing_document.finalized')
        ->whereRaw("payload->>'billing_document_id' = ?", [$id])
        ->update(['published_at' => null, 'attempts' => 1, 'dead_lettered_at' => null]);

    $this->artisan('ventpay:ledger-backfill-voids')->assertFailed();

    expect(DB::table('journal_entries')->where('source_event_id', VoidEvent::idFor($id))->exists())->toBeFalse();
});

it('a ledger_fx_as_of üres vagy relatív értéke HIBA, nem csendben a mai nap', function (string $asOf) {
    // A bizonylat véglegesítése le van könyvelve (HUF, tehát nincs jegyzése,
    // amit a javítás átvenne) — így az érvénytelenítés eljut az
    // átváltási pillanat ellenőrzéséig, ahelyett hogy a véglegesítésre várna.
    $documentId = (string) Str::uuid();
    app(PostLedgerEntries::class)->handle(new OutboxEvent(
        'billing_document.finalized',
        ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF'],
        FinalizedEvent::idFor($documentId),
        $this->tenant->id,
    ));

    expect(fn () => app(PostLedgerEntries::class)->handle(new OutboxEvent(
        'billing_document.voided',
        ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'currency' => 'HUF',
            'ledger_outstanding_minor' => 12_700, 'ledger_outstanding_tax_minor' => 2_700, 'ledger_fx_as_of' => $asOf],
        (string) Str::uuid(),
        $this->tenant->id,
    )))->toThrow(UnmappedLedgerEvent::class);
})->with(['üres' => '', 'most' => 'now', 'holnap' => 'tomorrow', 'csak dátum szóközzel' => '2026-08-10 10:00']);

it('a visszajátszás a token-bizonylatot kihagyja — azt a token_package.voided könyveli', function () {
    // M6.4b: a scope-olt `billing_document.voided`-ot a ledger kihagyja. Ha a
    // parancs mégis elküldené, „könyvelt"-nek számolná, és a riport hamis
    // visszafordítást mutatna; ha a párját kezelné, kétszer fordítana vissza.
    untaxed_customer($customerId = app(Customers::class)->create('Token Vevő')->id);

    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, $this->huf))->id);

    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id);
    app(BillingDocuments::class)->finalize($document->id);
    app(BillingDocuments::class)->void($document->id, 'teszt');

    $this->artisan('ventpay:ledger-backfill-voids')
        ->expectsOutputToContain('0 reversed now, 0 already reversed, 1 with nothing to reverse here')
        ->assertSuccessful();

    expect(DB::table('journal_entries')->count())->toBe(0);
});

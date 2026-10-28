<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Ledger\Domain\AwaitingEarlierEvent;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Infrastructure\DatabaseReconciliation;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Ledger\Infrastructure\Query\DatabaseJournal;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\OutboxLookup;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Késve érkező és sorrendjükből kiesett könyvelési események (HUMAN-QUEUE #70
 * a, tulajdonosi döntés 2026-09-28).
 *
 * - Egy lezárt hónap eseménye az ELSŐ NYITOTT hónapba kerül, az eredeti
 *   dátumra hivatkozva (`booked_late_from`) — a zárás azt mondja, a hónap
 *   számai véglegesek, és egy csendben beírt tétel meghazudtolná.
 * - Egy bizonylat helyesbítője vagy érvénytelenítése nem könyvelődik, amíg a
 *   véglegesítése nincs lekönyvelve: a relay újrapróbálja.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'late-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->posting = app(PostLedgerEntries::class);

    $this->close = function (int $year, int $month): void {
        DB::table('accounting_periods')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => $year, 'month' => $month,
            'closed_at' => now(), 'closed_by' => 'sso-anna', 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $this->finalized = fn (string $documentId, string $at): OutboxEvent => new OutboxEvent(
        'billing_document.finalized',
        ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF', 'occurred_at' => $at],
        (string) Str::uuid(),
        $this->tenant->id,
    );
});

it('a LEZÁRT hónap eseménye az első nyitott hónapba kerül, az eredeti dátummal megjelölve', function () {
    ($this->close)(2026, 7);

    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-07-20T10:00:00+00:00'));

    $entry = DB::table('journal_entries')->first();

    // Augusztus eleje a bérlő naptárában (Budapest, nyári idő: UTC+2).
    expect(Carbon::parse((string) $entry->occurred_at)->equalTo(Carbon::parse('2026-07-31T22:00:00Z')))->toBeTrue()
        ->and(Carbon::parse((string) $entry->booked_late_from)->equalTo(Carbon::parse('2026-07-20T10:00:00Z')))->toBeTrue();

    // És a `/v1` főkönyvi export olvasója is látja (#94 f).
    $row = app(DatabaseJournal::class)->page(null, 10, settledBelow: PHP_INT_MAX)->entries[0];
    expect($row->bookedLateFrom?->equalTo(Carbon::parse('2026-07-20T10:00:00Z')))->toBeTrue();
});

it('egymás utáni lezárt hónapokon át az ELSŐ nyitottig lép', function () {
    ($this->close)(2026, 7);
    ($this->close)(2026, 8);

    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-07-20T10:00:00+00:00'));

    expect(Carbon::parse((string) DB::table('journal_entries')->value('occurred_at'))->equalTo(Carbon::parse('2026-08-31T22:00:00Z')))->toBeTrue();
});

it('az újranyitott hónapba viszont a saját napjára könyvel', function () {
    // Egy zárás, ami már nem áll: újranyitva. (Az alkalmazás-szerep nem
    // frissítheti a sort — az újranyitás a tulajdonos útja —, ezért eleve így
    // kerül be.)
    DB::table('accounting_periods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => 2026, 'month' => 7,
        'closed_at' => now()->subDay(), 'closed_by' => 'sso-anna',
        'reopened_at' => now(), 'reopened_by' => 'sso-anna', 'reopen_reason' => 'hiba',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-07-20T10:00:00+00:00'));

    $entry = DB::table('journal_entries')->first();

    expect(Carbon::parse((string) $entry->occurred_at)->equalTo(Carbon::parse('2026-07-20T10:00:00Z')))->toBeTrue()
        ->and($entry->booked_late_from)->toBeNull();
});

it('a nyitott hónap eseménye nincs megjelölve', function () {
    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-07-20T10:00:00+00:00'));

    expect(DB::table('journal_entries')->value('booked_late_from'))->toBeNull();
});

it('a helyesbítő VÁR, amíg a véglegesítése nincs lekönyvelve — és utána könyvel', function () {
    $documentId = (string) Str::uuid();

    $credited = new OutboxEvent('billing_document.credited', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700,
        'receivable_relief_minor' => 12_700, 'refund_due_minor' => 0, 'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id);

    expect(fn () => $this->posting->handle($credited))->toThrow(AwaitingEarlierEvent::class);
    expect(DB::table('journal_entries')->count())->toBe(0);

    // A véglegesítés befut — a saját, determinisztikus azonosítójával.
    $finalized = ($this->finalized)($documentId, '2026-07-20T10:00:00+00:00');
    $this->posting->handle(new OutboxEvent($finalized->name, $finalized->payload, FinalizedEvent::idFor($documentId), $this->tenant->id));

    $this->posting->handle($credited);

    expect(DB::table('journal_entries')->pluck('description')->all())->toBe(['Billing document finalised', 'Credit note issued']);
});

it('a relay által már LEFOGLALT, de le nem könyvelt véglegesítés mellett is vár — a főkönyvet kérdezi, nem az outboxot', function () {
    // A második relay a lefoglalás pillanatában már „kézbesítettnek" látná az
    // outbox-sort (a `published_at` a dispatch ELŐTT íródik); a főkönyvben
    // viszont még nincs tétel — és ha a véglegesítés elbukik, nem is lesz.
    $documentId = (string) Str::uuid();
    DB::table('outbox_events')->insert([
        'id' => FinalizedEvent::idFor($documentId), 'tenant_id' => $this->tenant->id, 'name' => 'billing_document.finalized',
        'payload' => json_encode(['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF']),
        'attempts' => 0, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $this->posting->handle(new OutboxEvent('billing_document.voided', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'currency' => 'HUF',
        'ledger_outstanding_minor' => 12_700, 'ledger_outstanding_tax_minor' => 2_700,
    ], (string) Str::uuid(), $this->tenant->id)))->toThrow(AwaitingEarlierEvent::class);
});

it('a token-csomag javítása a token-eladás lekönyvelésére vár', function () {
    $documentId = (string) Str::uuid();

    expect(fn () => $this->posting->handle(new OutboxEvent('token_package.voided', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF',
        'ledger_outstanding_minor' => 12_700, 'ledger_outstanding_tax_minor' => 2_700,
    ], (string) Str::uuid(), $this->tenant->id)))->toThrow(AwaitingEarlierEvent::class);
});

it('a könyvelés a hónapzárás zárját tartja — egy párhuzamos zárás nem csúszhat el mellette', function () {
    // A teszt tranzakciója nyitva tartja a könyvelés osztott zárját; egy
    // másik kapcsolat a zárás KIZÁRÓLAGOS zárját most nem kaphatja meg.
    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-07-20T10:00:00+00:00'));

    $taken = DB::connection('pgsql_owner')->selectOne(
        'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
        [DatabaseReconciliation::PERIOD_LOCK_NAMESPACE, $this->tenant->id],
    );

    if ($taken->taken) {
        // Should not happen — but a session lock left on the owner connection
        // would outlive this test.
        DB::connection('pgsql_owner')->select('select pg_advisory_unlock(hashtext(?), hashtext(?))', [
            DatabaseReconciliation::PERIOD_LOCK_NAMESPACE, $this->tenant->id,
        ]);
    }

    expect($taken->taken)->toBeFalse();
});

it('kézi tétel LEZÁRT hónapba nem kerül — elutasítva, nem áthelyezve', function () {
    ($this->close)(2026, 7);

    $huf = app(Currencies::class)->get('HUF');
    $draft = new JournalEntryDraft('Kézi helyesbítés', $huf, [
        JournalLineDraft::debit('1100', Money::of(100, $huf), Money::of(100, $huf)),
        JournalLineDraft::credit('1200', Money::of(100, $huf), Money::of(100, $huf)),
    ], new DateTimeImmutable('2026-07-15T10:00:00Z'));

    expect(fn () => app(LedgerPoster::class)->postManual($draft, 'sso-anna', 'sso-bela'))
        ->toThrow(RuntimeException::class, 'closed through 2026-07');
});

it('egy lezárt hónap ELŐTTI, soha le nem zárt hónap sem nyitott — a tétel a zárás UTÁN kerül', function () {
    // Augusztus zárása azt mondja, június és július is végleges.
    ($this->close)(2026, 8);

    $this->posting->handle(($this->finalized)((string) Str::uuid(), '2026-06-20T10:00:00+00:00'));

    expect(Carbon::parse((string) DB::table('journal_entries')->value('occurred_at'))->equalTo(Carbon::parse('2026-08-31T22:00:00Z')))->toBeTrue();
});

it('a RELAY a várakozó helyesbítőt újrapróbálásra teszi, és a véglegesítés után lekönyveli', function () {
    Queue::fake();

    $this->travelTo('2026-04-10 09:00:00');
    $documentId = $this->createFinalizableDocument($this->tenant->id, 12_700, 2_700);
    $documents = app(BillingDocuments::class);
    $documents->finalize($documentId);
    $documents->credit($documentId, Money::of(12_700, app(Currencies::class)->get('HUF')), 'Elállás', 'k-1');

    // A véglegesítés éppen újrapróbálásra vár.
    DB::table('outbox_events')->where('id', FinalizedEvent::idFor($documentId))
        ->update(['attempts' => 1, 'available_at' => now()->addHour()]);

    $relay = app(RelayOutbox::class);
    $relay->handle();

    $credited = DB::table('outbox_events')->where('name', 'billing_document.credited')->first();

    expect($credited->published_at)->toBeNull()
        ->and((int) $credited->attempts)->toBe(1)
        ->and(DB::table('journal_entries')->where('description', 'Credit note issued')->exists())->toBeFalse();

    // A véglegesítés sorra kerül, és lekönyvelődik; a helyesbítő a saját
    // ablakában utána.
    DB::table('outbox_events')->where('id', FinalizedEvent::idFor($documentId))->update(['available_at' => now()]);
    $relay->handle();
    DB::table('outbox_events')->where('id', $credited->id)->update(['available_at' => now()]);
    $relay->handle();

    expect(DB::table('journal_entries')->orderBy('sequence')->pluck('description')->all())
        ->toBe(['Billing document finalised', 'Credit note issued']);
});

it('ha a véglegesítés napjára azóta MÁS olvasat érkezett, az érvénytelenítés hangosan megáll — nem csendes maradvány', function () {
    // 2026-10-15 óta a HELYESBÍTŐ a saját napján vált (#70 b, ADR 0011); a
    // void, a leírás és az ÁFA-visszafordítás marad a véglegesítés jegyzésén,
    // és rájuk ez az őr továbbra is köt.
    // Devizás átváltás: a valódi árfolyamforrás, ahogy az aranyminták futtatják.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $reading = function (string $rate, string $fetchedAt): void {
        DB::table('fx_rates')->insert([
            'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate,
            'quote_date' => '2026-08-10', 'source' => Config::get('ventpay.fx.provider'),
            'fetched_at' => $fetchedAt, 'created_at' => now(), 'updated_at' => now(),
        ]);
    };

    $reading('400', '2026-08-10T09:20:00Z');
    $documentId = (string) Str::uuid();

    $this->posting->handle(new OutboxEvent('billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-10T10:00:00+00:00',
    ], FinalizedEvent::idFor($documentId), $this->tenant->id));

    // Egy javított olvasat ugyanarra a napra.
    $reading('401', '2026-08-12T09:20:00Z');

    expect(fn () => $this->posting->handle(new OutboxEvent('billing_document.voided', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'ledger_outstanding_minor' => 12_700,
        'ledger_outstanding_tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-14T10:00:00+00:00', 'ledger_fx_as_of' => '2026-08-10T10:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id)))->toThrow(RuntimeException::class, 'another quotation');

    expect(DB::table('journal_entries')->where('description', 'Billing document voided')->exists())->toBeFalse();
});

it('a #70 ELŐTT, véletlen azonosítóval könyvelt véglegesítést is megtalálja — az outbox-soron át', function () {
    $documentId = (string) Str::uuid();
    $legacyId = (string) Str::uuid();
    $payload = ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF'];

    DB::table('outbox_events')->insert([
        'id' => $legacyId, 'tenant_id' => $this->tenant->id, 'name' => 'billing_document.finalized',
        'payload' => json_encode($payload), 'attempts' => 0, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->posting->handle(new OutboxEvent('billing_document.finalized', $payload, $legacyId, $this->tenant->id));

    $this->posting->handle(new OutboxEvent('billing_document.credited', $payload + [
        'receivable_relief_minor' => 12_700, 'refund_due_minor' => 0,
    ], (string) Str::uuid(), $this->tenant->id));

    expect(DB::table('journal_entries')->pluck('description')->all())->toBe(['Billing document finalised', 'Credit note issued']);
});

it('a helyesbítő a SAJÁT napján vált, és a követelésen maradó forint árfolyamnyereségként realizálódik (#70 b, ADR 0011)', function () {
    // Tulajdonosi döntés (2026-10-15): a helyesbítő a helyesbítés napjának
    // árfolyamán. A véglegesítés 400-on (50 800 Ft) vett fel követelést, a
    // helyesbítő 410-en (52 070 Ft) veszi le: a különbözet (1 270 Ft) a FIFO
    // lotból realizált árfolyamnyereség — a követelés forintja nullára zárul.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $quote = fn (string $date, string $rate) => DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => $date.'T09:20:00Z', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $quote('2026-08-09', '400');
    $documentId = (string) Str::uuid();

    $this->posting->handle(new OutboxEvent('billing_document.finalized', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'EUR',
        'occurred_at' => '2026-08-10T08:00:00+00:00',
    ], FinalizedEvent::idFor($documentId), $this->tenant->id));

    $quote('2026-08-14', '410');

    $this->posting->handle(new OutboxEvent('billing_document.credited', [
        'billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700,
        'receivable_relief_minor' => 12_700, 'refund_due_minor' => 0, 'currency' => 'EUR',
        'occurred_at' => '2026-08-14T10:00:00+00:00', 'ledger_fx_as_of' => '2026-08-14T10:00:00+00:00',
    ], (string) Str::uuid(), $this->tenant->id));

    $credit = DB::table('journal_entries')->where('description', 'Credit note issued')->value('id');
    $gain = DB::table('journal_entries')->where('description', 'Realised exchange gain')->first();

    expect((int) DB::table('journal_lines')->where('journal_entry_id', $credit)->where('account_code', '1200')->value('huf_amount_minor'))->toBe(52_070)
        ->and($gain)->not->toBeNull()
        ->and((string) $gain->currency)->toBe('HUF')
        ->and((string) $gain->realises_entry_id)->toBe((string) $credit)
        ->and((string) $gain->realises_currency)->toBe('EUR')
        ->and((int) DB::table('journal_lines')->where('journal_entry_id', $gain->id)->where('account_code', '4800')->value('credit_minor'))->toBe(1_270)
        ->and((int) DB::table('journal_lines')->sum(DB::raw("case when account_code = '1200' then huf_amount_minor * (case when debit_minor > 0 then 1 else -1 end) else 0 end")))->toBe(0)
        ->and((int) DB::table('fx_lots')->sum('amount_remaining_minor'))->toBe(0);
});

it('determinisztikus találatnál a régi, outbox-alapú keresés LE SEM FUT', function () {
    $calls = 0;
    app()->instance(OutboxLookup::class, new class($calls) implements OutboxLookup
    {
        public function __construct(private int &$calls) {}

        public function idsFor(string $eventName, string $payloadKey, string $value): array
        {
            $this->calls++;

            return [];
        }
    });
    app()->forgetInstance(PostLedgerEntries::class);
    $posting = app(PostLedgerEntries::class);

    $documentId = (string) Str::uuid();
    $payload = ['billing_document_id' => $documentId, 'total_minor' => 12_700, 'tax_minor' => 2_700, 'currency' => 'HUF'];
    $posting->handle(new OutboxEvent('billing_document.finalized', $payload, FinalizedEvent::idFor($documentId), $this->tenant->id));

    $posting->handle(new OutboxEvent('billing_document.credited', $payload + [
        'receivable_relief_minor' => 12_700, 'refund_due_minor' => 0,
    ], (string) Str::uuid(), $this->tenant->id));

    expect($calls)->toBe(0)
        ->and(DB::table('journal_entries')->where('description', 'Credit note issued')->exists())->toBeTrue();
});

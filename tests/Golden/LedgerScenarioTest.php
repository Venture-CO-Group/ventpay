<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Ledger\Application\PostLedgerEntries;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Aranyminta: események sorozata → a `journal_lines` halmaza, BITRE.
 *
 * A fixture-ök nem a kód kimenetéből készültek, hanem a spec 14.2 tükréből és
 * 14.3 tételeiből, kézzel. Ez a különbség teszi őket bizonyítékká: egy
 * futtatásból generált elvárás csak azt állítja, hogy a kód ugyanaz maradt,
 * nem azt, hogy helyes.
 *
 * **A fixture-t soha nem igazítjuk a kódhoz.** Piros teszt esetén
 * alapértelmezésben a kód hibás; ha mégis a fixture téves, az külön commit,
 * külön review, indoklással (tizennegyedik tiltás).
 */
beforeEach(function () {
    // A ledger a kérdés. A többi modul listenerei külön tesztekben élnek, és
    // egy Invoicing-hiba nem tehet pirosra egy könyvelési aranymintát.
    Queue::fake();

    // A konverter csak a BEÁLLÍTOTT forrás jegyzéseit olvassa; a fixture
    // ugyanezt a forrást írja. Egy null driver kitalált árfolyama nem
    // hivatkozható jegyzés, és egy aranyminta nem épülhet rá.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'golden', 'name' => 'Golden', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

/**
 * @return list<array{0: string}>
 */
function ledger_scenarios(): array
{
    // __DIR__, nem base_path(): a datasetet a Pest a gyűjtési fázisban hívja,
    // amikor az alkalmazás még nem áll.
    $files = glob(__DIR__.'/fixtures/*.json') ?: [];
    sort($files);

    return array_map(fn (string $path): array => [basename($path)], $files);
}

/**
 * The scenario's quotations, loaded for whichever test posts its events.
 *
 * ONE PLACE, because the net-zero test skipped it: it posted the events with
 * no rates loaded, so a foreign-currency scenario could not even reach the
 * assertion — and a forint residue after a reversal was invisible to it.
 *
 * @param  array<string, mixed>  $scenario
 */
function golden_load_fx(array $scenario): void
{
    foreach ($scenario['fx'] ?? [] as $rate) {
        DB::table('fx_rates')->insert([
            'id' => (string) Str::uuid(),
            'currency' => $rate['currency'],
            'unit' => $rate['unit'] ?? 1,
            'rate' => $rate['rate'],
            'quote_date' => $rate['quote_date'],
            'source' => Config::get('ventpay.fx.provider'),
            'fetched_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

it('a forgatókönyv tételei bitre egyeznek az aranymintával', function (string $file) {
    /** @var array{name: string, fx?: list<array{currency: string, rate: string, quote_date: string, unit?: int}>, events: list<array{name: string, payload: array<string, mixed>}>, expected_entries: list<array{description: string, currency: string, lines: list<array{0: string, 1: string, 2: int, 3: int}>}>} $scenario */
    $scenario = json_decode(
        (string) file_get_contents(__DIR__.'/fixtures/'.$file),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    golden_load_fx($scenario);

    $posting = app(PostLedgerEntries::class);

    foreach ($scenario['events'] as $event) {
        $posting->handle(new OutboxEvent(
            name: $event['name'],
            payload: $event['payload'],
            id: golden_event_id($event),
            tenantId: $this->tenant->id,
        ));
    }

    $entries = DB::table('journal_entries')->orderBy('sequence')->get();

    expect($entries)->toHaveCount(
        count($scenario['expected_entries']),
        "{$scenario['name']}: más számú tétel keletkezett, mint amit az aranyminta vár."
    );

    foreach ($scenario['expected_entries'] as $index => $expected) {
        $entry = $entries[$index];

        expect($entry->description)->toBe($expected['description'])
            ->and($entry->currency)->toBe($expected['currency']);

        $lines = DB::table('journal_lines')
            ->where('journal_entry_id', $entry->id)
            ->orderBy('line_number')
            ->get()
            ->map(fn (object $line): array => [
                (string) $line->account_code,
                (int) $line->debit_minor > 0 ? 'D' : 'C',
                (int) $line->debit_minor > 0 ? (int) $line->debit_minor : (int) $line->credit_minor,
                (int) $line->huf_amount_minor,
            ])
            ->all();

        expect($lines)->toBe(
            array_map(fn (array $line): array => [$line[0], $line[1], $line[2], $line[3]], $expected['lines']),
            "{$scenario['name']} / {$expected['description']}: a tétel sorai eltérnek az aranymintától."
        );
    }
})->with(ledger_scenarios());

it('minden forgatókönyv végén a mérleg egyensúlyban van', function (string $file) {
    /** @var array{name: string, fx?: list<array{currency: string, rate: string, quote_date: string, unit?: int}>, events: list<array{name: string, payload: array<string, mixed>}>} $scenario */
    $scenario = json_decode(
        (string) file_get_contents(__DIR__.'/fixtures/'.$file),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    golden_load_fx($scenario);

    $posting = app(PostLedgerEntries::class);

    foreach ($scenario['events'] as $event) {
        $posting->handle(new OutboxEvent(
            name: $event['name'],
            payload: $event['payload'],
            id: golden_event_id($event),
            tenantId: $this->tenant->id,
        ));
    }

    /** @var object{debits: string, credits: string, huf_debits: string, huf_credits: string} $totals */
    $totals = DB::table('journal_lines')->selectRaw(
        'coalesce(sum(debit_minor), 0) as debits, coalesce(sum(credit_minor), 0) as credits,
         coalesce(sum(case when debit_minor > 0 then huf_amount_minor else 0 end), 0) as huf_debits,
         coalesce(sum(case when credit_minor > 0 then huf_amount_minor else 0 end), 0) as huf_credits'
    )->first();

    expect((int) $totals->debits)->toBe((int) $totals->credits, "{$scenario['name']}: a mérleg nincs egyensúlyban.")
        // És forintban is. Soronként konvertálva ez az, ami elromlana — a
        // deviza stimmel, a forint egy fillérrel nem.
        ->and((int) $totals->huf_debits)->toBe(
            (int) $totals->huf_credits,
            "{$scenario['name']}: a FORINTOSÍTOTT mérleg nincs egyensúlyban."
        );
})->with(ledger_scenarios());

it('az ellentételezés után a nettó hatás NULLA', function (string $file) {
    /** @var array{name: string, net_zero?: bool, fx?: list<array{currency: string, rate: string, quote_date: string, unit?: int}>, events: list<array{name: string, payload: array<string, mixed>}>} $scenario */
    $scenario = json_decode(
        (string) file_get_contents(__DIR__.'/fixtures/'.$file),
        true,
        flags: JSON_THROW_ON_ERROR
    );

    if (($scenario['net_zero'] ?? false) !== true) {
        // A legtöbb forgatókönyv nem nullázódik ki — egy kifizetett számla
        // bevétel marad. Csak az állítja ezt, amelyik tényleg visszafordul.
        expect(true)->toBeTrue();

        return;
    }

    golden_load_fx($scenario);

    $posting = app(PostLedgerEntries::class);

    foreach ($scenario['events'] as $event) {
        $posting->handle(new OutboxEvent(
            name: $event['name'],
            payload: $event['payload'],
            id: golden_event_id($event),
            tenantId: $this->tenant->id,
        ));
    }

    // THE FORINT COLUMN TOO — it is the book currency. This test used to
    // sum only the entry-currency column, so a reversal converted at a
    // different rate left a forint residue it could not see.
    $hufBalances = DB::table('journal_lines')
        ->selectRaw('account_code, sum(case when debit_minor > 0 then huf_amount_minor else -huf_amount_minor end) as net')
        ->groupBy('account_code')
        ->pluck('net', 'account_code')
        ->map(fn (mixed $net): int => (int) $net)
        ->all();

    foreach ($hufBalances as $account => $net) {
        expect($net)->toBe(0, "{$scenario['name']}: a(z) {$account} számla FORINT-egyenlege {$net}, nem nulla.");
    }

    $balances = DB::table('journal_lines')
        ->selectRaw('account_code, sum(debit_minor) - sum(credit_minor) as net')
        ->groupBy('account_code')
        ->pluck('net', 'account_code')
        ->map(fn (mixed $net): int => (int) $net)
        ->all();

    foreach ($balances as $account => $net) {
        expect($net)->toBe(0, "{$scenario['name']}: a(z) {$account} számla egyenlege {$net}, nem nulla.");
    }
})->with(ledger_scenarios());

it('van aranyminta, és minden kötelező forgatókönyv megvan', function () {
    // Enélkül a fenti tesztek üres adathalmazon zöldek — a legrosszabb fajta
    // zöld, mert bizonyítéknak látszik. Tíz a terv szerinti kötelező készlet,
    // a tizenegyedik a kedvezményes eset: azt egy review-kör tette hozzá,
    // miután kiderült, hogy a „bevétel a végösszeg mínusz az ÁFA, nem a
    // listaár" állítást egyetlen forgatókönyv sem mérte. A tizennegyedik a
    // behajthatatlan követelés ÁFÁ-jának visszafordítása (HUMAN-QUEUE #1/b),
    // a tizenötödik pedig a helyesbítő ÉS a leírás egy bizonylaton — azt a
    // második reviewer hiányolta, pont ott, ahol két blokkoló lakott. A
    // tizenhatodik és a tizenhetedik az érvénytelenítés: annak nem volt
    // leképzése, és egy érvénytelen bizonylat követelése, bevétele és ÁFÁ-ja
    // a ledgerben maradt (PR #46 reviewere) — a tizenhetedik a helyesbítő
    // utáni érvénytelenítés, ahol a teljes végösszeg visszafordítása kétszer
    // vezetné ki a helyesbített részt. A tizennyolcadik ugyanez devizában,
    // elmozdult árfolyammal: a visszafordítás az EREDETI jegyzésen vált át,
    // különben a forint-oszlop — a főkönyv — maradványt tart. A 19–24. a
    // token-lánc ÁFÁ-ja (M6.4b): egycélú utalvány, az ÁFA a vásárláskor. A
    // 25. a részfogyasztás utáni jóváírás (M6.4b PR 6). A 26. a visszatérítés,
    // ami visszajött (HUMAN-QUEUE #37): a kötelezettség újra megnyílik. A 27.
    // ugyanez devizában, elmozdult árfolyammal: a visszatérítés jegyzésén vált.
    // A 28. a devizás helyesbítő (HUMAN-QUEUE #70 b): az alapszámla jegyzésén.
    // A 29. a devizás leírás: a véglegesítés jegyzésén (PR #85 review). A 30.
    // a Stripe-határon kerekített HUF-díj (HUMAN-QUEUE #97 a): a ledger a MÁR
    // kerekített, egész forintos összeget kapja. A 31. a díj saját devizájú
    // könyvelése (HUMAN-QUEUE #97 b): EUR terhelés, HUF díj, két külön tétel,
    // FX-konverzió nélkül. A 32. a lezárt bizonylatra befutó pénz (HUMAN-QUEUE
    // #85): visszajáró, majd visszatérítés. A 33. a visszajött visszatérítés
    // jóváírása a következő bizonylaton (#93 b): kiegyenlítés, nem engedmény.
    // A 34–35. a leírt követelés megtérülése (#91), a visszafordítás után és
    // előtt. A 36. a realizált árfolyamnyereség (ADR 0011): a devizás
    // követelés FIFO-lotja és a kifizetés forintja közti különbözet. A 37.
    // az elvesztett chargeback token-rendelésen (#87): a fel nem használt rész
    // helyesbítője a követelést csökkenti, visszajárót nem könyvel. A 38. a
    // merchant-forgalom (ADR 0012 6., Connect V2b): fizetés, visszatérítés és
    // elvesztett vita egy merchant saját fiókján — NULLA tétel. A 39. a bruttó
    // árazású bizonylat (M7.4, ADR 0008 2.): a bevétel a nettó, nem a kiírt
    // összeg. A 40–41. az eurós token-csomag (M6.14): a felszabadítás a vásárlás
    // könyvelt forintján, a jóváírás a saját napján, a különbözet realizálva.
    // Csak a darabszám-őr változott; a meglévő fixture-ök érintetlenek.
    expect(ledger_scenarios())->toHaveCount(41);
});

/**
 * The id the event would have in production: a finalisation's and a token
 * sale's are deterministic, because a correction finds the entry they booked
 * by it (HUMAN-QUEUE #70). Any other event's is random, as the outbox makes it.
 *
 * @param  array{name: string, payload: array<string, mixed>}  $event
 */
function golden_event_id(array $event): string
{
    $documentId = (string) ($event['payload']['billing_document_id'] ?? '');

    return match ($event['name']) {
        'billing_document.finalized' => FinalizedEvent::idFor($documentId),
        'token_package.purchased' => TokenPackageEvents::idFor('token_package.purchased', $documentId),
        default => (string) Str::uuid(),
    };
}

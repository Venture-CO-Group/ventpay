<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Contracts\LedgerReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * A lapozás, ami kihagyott egy tételt — és a javítás, ami nem hagyja.
 *
 * A `sequence`-et a `nextval` a BESZÚRÁSKOR adja, a sor viszont a COMMIT-kor
 * válik láthatóvá. A két sorrend nem ugyanaz: egy lassabb tranzakció ALACSONYABB
 * sorszámot kap és KÉSŐBB jelenik meg. A sorszám szerint lapozó olvasó tehát
 * túlléphet azon a ponton, ahova a tétel tartozik — és soha nem megy vissza
 * érte. Egy főkönyvi exportban ez hiányzó pénz, és semmi nem szól érte.
 *
 * Ez a teszt COMMITÁL, mert két kapcsolat kell hozzá: egy tranzakcióban tartott
 * író, és egy olvasó, aki közben lapoz.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);
    $this->journal = app(Journal::class);
    $this->owner = DB::connection('pgsql_owner');
    $this->huf = new Currency('HUF', 0);

    $this->tenant = Tenant::create([
        'slug' => 'race-'.Str::random(6), 'name' => 'Race Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->tenant->id, Mode::Test);

    // A tulajdonosi kapcsolat is RLS alatt van (FORCE), tehát a sajátjára is
    // be kell állítani a bérlőt — különben a beszúrás a policy-n bukna el.
    $this->owner->statement('select set_config(?, ?, false), set_config(?, ?, false)', [
        (string) config('ventpay.tenancy.session_variable'),
        $this->tenant->id,
        (string) config('ventpay.tenancy.mode_variable'),
        'false',
    ]);
});

afterEach(function () {
    if ($this->owner->transactionLevel() > 0) {
        $this->owner->rollBack();
    }

    $this->clearCommittedData();
});

function post_entry(string $description): string
{
    $money = Money::of(1_000, test()->huf);

    return test()->ledger->post(new JournalEntryDraft(
        description: $description,
        currency: test()->huf,
        lines: [
            JournalLineDraft::debit('1200', $money, $money),
            JournalLineDraft::credit('4100', $money, $money),
        ],
    ))->id;
}

/**
 * Egy tétel, ami MÉG NYITOTT tranzakcióban van: sorszáma megvan, láthatósága
 * nincs. Pontosan az az alak, ami a lapozást megtörte.
 */
function begin_slow_entry(string $description): string
{
    $owner = test()->owner;
    $id = (string) Str::uuid();
    $now = Carbon::now();

    $owner->beginTransaction();

    $owner->table('journal_entries')->insert([
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'occurred_at' => $now,
        'description' => $description,
        'currency' => 'HUF',
        'line_count' => 2,
        'total_minor' => 1_000,
        'manual' => false,
        'created_by' => 'system',
        'trace_id' => (string) Str::uuid(),
        'xact_id' => $owner->raw('pg_current_xact_id()::text::bigint'),
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    foreach ([['1200', 1_000, 0], ['4100', 0, 1_000]] as $index => [$account, $debit, $credit]) {
        $owner->table('journal_lines')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => test()->tenant->id,
            'journal_entry_id' => $id,
            'line_number' => $index + 1,
            'account_code' => $account,
            'debit_minor' => $debit,
            'credit_minor' => $credit,
            'currency' => 'HUF',
            'huf_amount_minor' => 1_000,
            'created_at' => $now,
        ]);
    }

    return $id;
}

/**
 * Végiglapoz, és visszaadja a tételek leírásait.
 *
 * @return list<string>
 */
function page_everything(): array
{
    $seen = [];
    $cursor = null;

    do {
        $page = test()->journal->page($cursor, 1);

        foreach ($page->entries as $entry) {
            $seen[] = $entry->description;
        }

        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    return $seen;
}

it('a REPÜLÉSBEN lévő tételt nem előzi meg a lapozás', function () {
    // A lassú tétel alacsonyabb sorszámot kap, de később válik láthatóvá.
    $slow = begin_slow_entry('lassu');

    // A gyors tétel magasabb sorszámot kap és azonnal commitál.
    post_entry('gyors');

    // A javítás nélkül ez a lap visszaadná a „gyors" tételt, a kurzor
    // túllépne a „lassu" sorszámán, és a „lassu" SOHA nem jelenne meg.
    $before = page_everything();

    expect($before)->not->toContain('lassu');
    expect($before)->not->toContain('gyors');

    $this->owner->commit();

    // És most mindkettő megjelenik, KÖNYVELÉSI sorrendben.
    expect(page_everything())->toBe(['lassu', 'gyors']);

    expect(DB::table('journal_entries')->where('id', $slow)->exists())->toBeTrue();
});

it('a főkönyvi kivonat UGYANAZT a halmazt írja le, mint a lapok', function () {
    // Ha a kivonat a repülésben lévő tételt is beszámítaná, a `balances`
    // olyan tételekről felelne, amiket az olvasó soha nem kap meg.
    post_entry('lathato');
    begin_slow_entry('lassu');
    post_entry('szinten-lathato');

    // A „lathato" a lassú tranzakció ELŐTT commitált, tehát elszámolt: mind a
    // lapok, mind a kivonat tartalmazza. A „lassu" és a mögötte sorszámozott
    // „szinten-lathato" viszont a horizonton túl van — és ami számít: a kettő
    // UGYANOTT húzza meg a határt.
    $balance = $this->journal->trialBalance();
    $paged = page_everything();

    expect($paged)->toBe(['lathato']);
    expect($balance['1200']['debit'])->toBe(1_000);

    $this->owner->commit();

    expect(page_everything())->toBe(['lathato', 'lassu', 'szinten-lathato']);
    expect($this->journal->trialBalance()['1200']['debit'])->toBe(3_000);
});

it('a SAJÁT tranzakció írásai láthatók maradnak', function () {
    // Egy hívó, aki könyvel és utána ugyanabban a tranzakcióban exportál, lássa
    // amit épp leírt. Enélkül a horizont a saját írásait is elrejtené.
    DB::transaction(function (): void {
        post_entry('sajat');

        expect(page_everything())->toBe(['sajat']);
    });
});

it('a KÉSLEKEDŐ tétel megkülönböztethető a lap végétől', function () {
    // Egy null kurzor egyedül nem tudja megmondani, hogy „ennyi van" vagy
    // „ennyi ülepedett le". Egy beragadt tranzakció mellett az export
    // tetszőleges ideig némán hiányos lenne, és az exportáló nem tudná meg.
    post_entry('lathato');
    begin_slow_entry('lassu');
    // Ez a tétel LÁTHATÓ — commitált —, de a horizonton túl van, mert egy
    // nála régebbi író még repül. Pont ezt tartja vissza a lapozás, és pont
    // erről kell szólnia a jelzésnek.
    post_entry('visszatartott');

    $export = app(LedgerReport::class)->page(null, 10);

    expect($export->page->entries)->toHaveCount(1)
        ->and($export->page->nextCursor)->toBeNull()
        ->and($export->withheld)->toBeTrue();

    $this->owner->commit();

    $after = app(LedgerReport::class)->page(null, 10);

    expect($after->withheld)->toBeFalse()
        ->and($after->page->entries)->toHaveCount(3);
});

it('IDEGEN klaszterből visszaállított tétel nem tűnik el', function () {
    // A `xact_id` egy klaszter-lokális számláló értéke közönséges bigint
    // oszlopban: túléli a dumpot. Az ÚJ klaszterben a számláló nulláról indul,
    // a visszaállított sorok meg a régi, magas értékeket hordozzák — a puszta
    // „kisebb, mint xmin" szabály mindet kizárná. A válasz ilyenkor üres
    // főkönyvet és `balances: true`-t adna: a könyvek üresek és rendben vannak.
    $id = post_entry('visszaallitott');

    $this->owner->table('journal_entries')->where('id', $id)->update([
        // Egy idegen epoch számlálója, jóval a mostani fölött.
        'xact_id' => 9_000_000_000_000,
    ]);

    // Enélkül a teszt ÜRESEN igaz: nincs repülésben lévő író, tehát a sor a
    // „kisebb, mint a horizont" ágon is átmenne, és akkor is zöld lenne, ha az
    // update némán elmarad — vagy ha valaki UPDATE-tiltó triggert tesz a
    // táblára. Ez a két állítás köti a mérést ahhoz az ághoz, amiért íródott.
    expect((int) $this->owner->table('journal_entries')->where('id', $id)->value('xact_id'))
        ->toBe(9_000_000_000_000);
    expect($this->journal->settledBelow())->toBeLessThan(9_000_000_000_000);

    $export = app(LedgerReport::class)->page(null, 10);

    expect($export->page->entries)->toHaveCount(1)
        ->and($export->page->entries[0]->description)->toBe('visszaallitott')
        ->and($export->trialBalance['1200']['debit'])->toBe(1_000);
});

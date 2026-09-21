<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Reconciliation\MonthNotReconciled;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationItemType;
use App\Modules\Ledger\Infrastructure\ProviderLedger;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 14.5. A packet fegyelme egyetlen mondatban: az eltérés sort kap,
 * és a sor nyitva marad, amíg egy EMBER meg nem magyarázza. Automatikus
 * elsimítás nincs — egy korrekciós tétel, amit az ír, ami az eltérést találta,
 * semmit nem magyaráz és mindent elfed, a következő hónap pedig egy önmagával
 * egyező számból indul, ok nélkül.
 */
const HUF = 'HUF';

beforeEach(function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-04-02T09:00:00Z'));

    $this->huf = new Currency(HUF, 0);
    // A BÉRLŐ márciusa, nem az UTC-é. A zárás a bérlő naptárát kéri számon —
    // és élesben a napi futások minden UTC-napot lefednek, tehát a helyi
    // hónap két végén lógó órák is megvannak. Egy UTC-hónapra szűkített
    // tesztablak ezt a valóságot nem utánozza.
    $this->from = Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest');
    $this->until = Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest');

    // Nem itt oldjuk fel: a `SettledMovements` kötést a tesztek cserélik le,
    // és egy korán felépített rekonciliáló az EREDETI olvasót tartaná meg.
});

/**
 * A rekonciliáló, a mai kötésekkel.
 */
function reconciler(): Reconciliation
{
    return app(Reconciliation::class);
}

afterEach(fn () => Carbon::setTestNow());

/**
 * Egy oldal a szolgáltató könyvéből, KIBONTOTT forrásobjektummal.
 *
 * Az adapter `expand[]=data.source`-t kér, tehát élesben MINDIG objektumot
 * kap — egy sztringet adó fixtúra pont azt az ágat hagyja ki, ami valójában
 * fut, és a forrás típusa dönti el, melyik azonosítóra kulcsolunk.
 *
 * @param  list<array{id: string, source: ?string, type: string, gross: int, fee: int}>  $rows
 */
function stripe_balance_page(array $rows, bool $hasMore = false): array
{
    return [
        'object' => 'list',
        'has_more' => $hasMore,
        'data' => array_map(fn (array $row): array => [
            'id' => $row['id'],
            'object' => 'balance_transaction',
            'type' => $row['type'],
            'amount' => $row['gross'],
            'fee' => $row['fee'],
            'net' => $row['gross'] - $row['fee'],
            'currency' => 'huf',
            'created' => Carbon::parse('2026-03-15T10:00:00Z')->getTimestamp(),
            'source' => $row['source'] === null ? null : source_object($row['source']),
        ], $rows),
    ];
}

/**
 * A forrásobjektum, abban az alakban, ahogy a szolgáltató kibontva küldi.
 *
 * @return array<string, mixed>
 */
function source_object(string $reference): array
{
    return match (substr($reference, 0, 3)) {
        're_' => ['id' => $reference, 'object' => 'refund', 'payment_intent' => 'pi_a_terheles'],
        'dp_' => ['id' => $reference, 'object' => 'dispute', 'payment_intent' => 'pi_a_terheles'],
        'po_' => ['id' => $reference, 'object' => 'payout'],
        default => ['id' => 'ch_'.substr($reference, 3), 'object' => 'charge', 'payment_intent' => $reference],
    };
}

/**
 * A szolgáltató könyve, és a bérlő tulajdonjoga a benne szereplő objektumokra.
 *
 * A kettő együtt jár: egy hivatkozás, amit ez a bérlő nem hozott létre, nem
 * az övé — és egy teszt, ami csak a könyvet állítja be, az attribúciót kerüli
 * meg, nem méri.
 *
 * @param  list<array{id: string, source: ?string, type: string, gross: int, fee: int}>  $rows
 */
function fake_provider_ledger(array $rows, bool $hasMore = false): void
{
    // EGY closure, egy megosztott állapoton. A `Http::fake` hívások gyűlnek, és
    // az elsőként illeszkedő minta nyer — egy második regisztráció sosem
    // futna le, tehát egy kétszer futtató teszt némán kétszer ugyanazt mérné.
    $state = ledger_state();

    $state['rows'] = $rows;
    $state['more'] = $hasMore;
    $state['fail'] = false;

    // A memo egy PARANCS élettartamára szól: azon belül ugyanaz az ablak
    // ugyanazt a választ adja. Egy teszt, ami menet közben másra cseréli a
    // szolgáltató könyvét, egy KÖVETKEZŐ futást modellez — az pedig friss
    // példánnyal indul.
    app()->forgetInstance(ProviderLedger::class);

    owned_by_tenant(array_values(array_filter(array_map(
        fn (array $row): ?string => $row['source'],
        $rows,
    ))));
}

/**
 * A megosztott állapot, amin az egyetlen `Http::fake` closure dolgozik.
 */
function ledger_state(): ArrayObject
{
    if (! app()->bound('teszt.konyv')) {
        $state = new ArrayObject(['rows' => [], 'more' => false, 'fail' => false]);
        app()->instance('teszt.konyv', $state);

        Http::fake([
            'api.stripe.com/v1/balance_transactions*' => fn () => $state['fail']
                ? Http::response(['error' => ['type' => 'api_error', 'code' => 'lock_timeout']], 500)
                : Http::response(stripe_balance_page($state['rows'], $state['more'])),
        ]);
    }

    /** @var ArrayObject<string, mixed> $bound */
    $bound = app('teszt.konyv');

    return $bound;
}

/**
 * A szolgáltató nem válaszol. Ugyanazon a closure-ön át, mert a `Http::fake`
 * hívások gyűlnek, és egy második regisztráció sosem futna le.
 */
function provider_unreachable(): void
{
    ledger_state()['fail'] = true;
    app()->forgetInstance(Reconciliation::class);
    app()->forgetInstance(ProviderLedger::class);
}

/**
 * A hivatkozások, amiket ez a bérlő hozott létre.
 *
 * Egy szolgáltatói fiók szolgál ki mindenkit, tehát a könyv a platformé — ez
 * a tábla mondja meg, melyik sora kié. Enélkül minden tranzakció idegen.
 *
 * @param  list<string>  $references
 */
function owned_by_tenant(array $references): void
{
    foreach ($references as $reference) {
        // Egy hivatkozás egyszer kerül be. A napi job kétszer futtatva
        // ugyanazokról a mozgásokról szól, és a tulajdonjog nem változik.
        if (DB::table('gateway_object_owners')
            ->where('provider', 'stripe')
            ->where('object_reference', $reference)
            ->exists()) {
            continue;
        }

        DB::table('gateway_object_owners')->insert([
            'provider' => 'stripe',
            'object_reference' => $reference,
            'object_kind' => match (substr($reference, 0, 3)) {
                're_' => 'refund',
                'dp_' => 'dispute',
                default => 'payment_intent',
            },
            'tenant_id' => app(TenantContext::class)->id(),
            'created_at' => now(),
        ]);
    }
}

/**
 * @param  list<array{reference: string, type: BalanceTransactionType, minor: int}>  $movements
 */
function our_movements(array $movements): void
{
    $huf = new Currency(HUF, 0);

    // A rekonciliáló `scoped`, tehát a konténer ugyanazt a példányt adná
    // vissza a csere UTÁN is — a RÉGI olvasóval. Egy teszt, ami kétszer futtat
    // más adatokkal, enélkül némán kétszer ugyanazt méri.
    app()->forgetInstance(Reconciliation::class);

    app()->instance(SettledMovements::class, new class($movements, $huf) implements SettledMovements
    {
        /** @param  list<array{reference: string, type: BalanceTransactionType, minor: int}>  $movements */
        public function __construct(private readonly array $movements, private readonly Currency $currency) {}

        public function currenciesUsed(): array
        {
            return [$this->currency];
        }

        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
            // A KÉRT devizát tiszteletben tartja. Eldobva a teszt a saját
            // fixtúráját mérné: minden futás HUF-ot kapna vissza, akármit
            // kértek, és a devizakeveredés észrevehetetlen lenne.
            if ($currency->code !== $this->currency->code) {
                return [];
            }

            return array_map(fn (array $m): SettledMovement => new SettledMovement(
                gatewayReference: $m['reference'],
                type: $m['type'],
                amount: Money::of($m['minor'], $this->currency),
                occurredAt: Carbon::parse('2026-03-15T10:00:00Z'),
            ), $this->movements);
        }
    });
}

it('egyező hónapra nulla eltérést ad — és megmondja, MIT hasonlított össze', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
        ['id' => 'txn_2', 'source' => 're_1', 'type' => 'refund', 'gross' => -1_000_000, 'fee' => 0],
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
        ['reference' => 're_1', 'type' => BalanceTransactionType::Refund, 'minor' => -10_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toBe([])
        ->and($result->balances())->toBeTrue()
        // A számok nélkül egy „nulla eltérés" megkülönböztethetetlen attól,
        // hogy semmit nem hasonlítottunk össze.
        ->and($result->providerTotal->amountMinor)->toBe(21_000)
        ->and($result->recordedTotal->amountMinor)->toBe(21_000);
});

it('a szolgáltatónál megvan, nálunk nincs → missing_event', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::MissingEvent)
        ->and($result->findings[0]->externalReference)->toBe('pi_ismeretlen')
        ->and($result->findings[0]->internalReference)->toBeNull()
        // Pénz mozdult, és nem vettük észre — a teljes összeg az eltérés.
        ->and($result->findings[0]->difference->amountMinor)->toBe(31_000);
});

it('nálunk megvan, a szolgáltatónál nincs → unknown_transaction', function () {
    fake_provider_ledger([]);

    our_movements([
        ['reference' => 'pi_csak_nalunk', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::UnknownTransaction)
        ->and($result->findings[0]->internalReference)->toBe('pi_csak_nalunk')
        ->and($result->findings[0]->externalReference)->toBeNull()
        // Negatív: a szolgáltatónál ennyivel KEVESEBB van, mint nálunk.
        ->and($result->findings[0]->difference->amountMinor)->toBe(-31_000);
});

it('mindkettőnél megvan, más összeggel → amount_mismatch, a különbözet Money-ban', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 30_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::AmountMismatch)
        ->and($result->findings[0]->externalReference)->toBe('pi_1')
        ->and($result->findings[0]->internalReference)->toBe('pi_1')
        ->and($result->findings[0]->difference->amountMinor)->toBe(1_000)
        ->and($result->findings[0]->difference->currency->code)->toBe(HUF);
});

it('a szolgáltató díja nem eltérés — a bruttót hasonlítjuk, nem a nettót', function () {
    // A nettót olvasva a hónap pont a jutalékkal nem stimmelne, és minden
    // tranzakció eltérésnek látszana — ami után senki nem nézi a listát.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->result->findings)->toBe([]);
});

it('a kifizetés nem hiányzó esemény — nincs mögötte fizetés', function () {
    // Egy payout a szolgáltató egyenlegéről a bankunkba megy; nálunk nincs és
    // nem is lehet hozzá fizetés. Eltérésként jelentve minden hónap tele lenne
    // hamis tételekkel.
    fake_provider_ledger([
        ['id' => 'txn_p', 'source' => 'po_1', 'type' => 'payout', 'gross' => -2_000_000, 'fee' => 0],
    ]);

    our_movements([]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->result->findings)->toBe([]);
});

it('az eltérés sort kap, nyitott állapotban', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    /** @var object{type: string, state: string, explanation: ?string} $row */
    $row = DB::table('reconciliation_items')->first();

    expect($row->type)->toBe('missing_event')
        ->and($row->state)->toBe('open')
        ->and($row->explanation)->toBeNull();
});

it('a hó végi zárás elutasítja a zárást, ha van nyitott tétel', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))
        ->toThrow(MonthNotReconciled::class);

    expect(reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('megmagyarázva viszont zárható — és a magyarázat egy emberé', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    reconciler()->explain(
        $result->findings[0]->id,
        'A 2026-02-28-i terhelés a szolgáltatónál márciusban könyvelődött.',
        'sso-anna',
    );

    reconciler()->close(2026, 3, 'sso-bertold');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();

    /** @var object{state: string, explained_by: string} $row */
    $row = DB::table('reconciliation_items')->first();

    expect($row->state)->toBe('explained')
        ->and($row->explained_by)->toBe('sso-anna');
});

it('az üres magyarázat nem magyarázat', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect(fn () => reconciler()->explain($result->findings[0]->id, '   ', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open');
});

it('a zárás nem simítja el az eltérést korrekciós tétellel', function () {
    // A packet egyetlen tiltása. Egy ellentételező tétel, amit az ír, ami az
    // eltérést találta, semmit nem magyaráz — csak elveszi a nyomát.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;
    reconciler()->explain($result->findings[0]->id, 'Átvezetve kézzel.', 'sso-anna');
    reconciler()->close(2026, 3, 'sso-bertold');

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('a napi futás kétszer ugyanarra az ablakra egy sort hagy, nem kettőt', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_runs')->count())->toBe(1)
        ->and(DB::table('reconciliation_items')->count())->toBe(1);
});

it('a magyarázat túléli az újrafuttatást', function () {
    // Enélkül a napi job minden éjjel eltörölné, amit egy ember aznap leírt.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;
    reconciler()->explain($result->findings[0]->id, 'Késve könyvelt terhelés.', 'sso-anna');

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('explained')
        ->and(DB::table('reconciliation_items')->value('explanation'))->toBe('Késve könyvelt terhelés.');
});

it('a lapozott választ végigolvassa', function () {
    // Egy forgalmas hónap tízezer mozgás. Az első oldalnál megállva a
    // rekonciliáció minden további tranzakciót „nálunk van, ott nincs"-ként
    // jelentene.
    Http::fake(function ($request) {
        $hasCursor = str_contains($request->url(), 'starting_after');

        return Http::response(stripe_balance_page(
            $hasCursor
                ? [['id' => 'txn_2', 'source' => 'pi_2', 'type' => 'charge', 'gross' => 1_000_000, 'fee' => 0]]
                : [['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0]],
            hasMore: ! $hasCursor,
        ));
    });

    owned_by_tenant(['pi_1', 'pi_2']);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
        ['reference' => 'pi_2', 'type' => BalanceTransactionType::Charge, 'minor' => 10_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toBe([])
        ->and($result->providerTotal->amountMinor)->toBe(41_000);
});

it('devizás eltérés árfolyam miatt → fx_difference, külön kezelve', function () {
    // A vevőt euróban terhelték, a szolgáltató forintban számolt el. A két
    // szám ELTÉRÉSE nem hiba, hanem a lényeg — ezért van saját típusa: a
    // kérdés az, hogy az árfolyam magyarázza-e, és azt csak ember mondhatja
    // meg. Az `amount_mismatch`-be keverve minden devizás tranzakció úgy
    // nézne ki, mint egy elrontott összeg.
    // A vevőt FORINTBAN terhelték (a mi sorunk is HUF), a szolgáltató viszont
    // euróban számolt el. A rögzítésünkhöz a MEGJELENÍTÉSI összeget kell mérni
    // — az elszámolási devizát ehhez hasonlítva két deviza minor unitját
    // vonnánk ki egymásból, ami nem szám.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response([
            'object' => 'list',
            'has_more' => false,
            'data' => [[
                'id' => 'txn_fx',
                'object' => 'balance_transaction',
                'type' => 'charge',
                'amount' => 7_900,
                'fee' => 0,
                'net' => 7_900,
                'currency' => 'eur',
                'created' => Carbon::parse('2026-03-15T10:00:00Z')->getTimestamp(),
                'source' => [
                    'id' => 'ch_fx',
                    'object' => 'charge',
                    'payment_intent' => 'pi_fx',
                    'currency' => 'huf',
                    'amount' => 3_100_000,
                ],
            ]],
        ]),
    ]);

    owned_by_tenant(['pi_fx']);

    our_movements([
        ['reference' => 'pi_fx', 'type' => BalanceTransactionType::Charge, 'minor' => 31_500],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::FxDifference)
        ->and($result->findings[0]->externalReference)->toBe('pi_fx')
        ->and($result->findings[0]->internalReference)->toBe('pi_fx')
        // A különbözet egész minor unit, semmi nem szorzott árfolyammal.
        ->and($result->findings[0]->difference->amountMinor)->toBe(-500);
});

it('a devizás eltérés nem keveredik az összeg-eltéréssel a zárásnál sem', function () {
    // A vevőt FORINTBAN terhelték (a mi sorunk is HUF), a szolgáltató viszont
    // euróban számolt el. A rögzítésünkhöz a MEGJELENÍTÉSI összeget kell mérni
    // — az elszámolási devizát ehhez hasonlítva két deviza minor unitját
    // vonnánk ki egymásból, ami nem szám.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response([
            'object' => 'list',
            'has_more' => false,
            'data' => [[
                'id' => 'txn_fx',
                'object' => 'balance_transaction',
                'type' => 'charge',
                'amount' => 7_900,
                'fee' => 0,
                'net' => 7_900,
                'currency' => 'eur',
                'created' => Carbon::parse('2026-03-15T10:00:00Z')->getTimestamp(),
                'source' => [
                    'id' => 'ch_fx',
                    'object' => 'charge',
                    'payment_intent' => 'pi_fx',
                    'currency' => 'huf',
                    'amount' => 3_100_000,
                ],
            ]],
        ]),
    ]);

    owned_by_tenant(['pi_fx']);

    our_movements([
        ['reference' => 'pi_fx', 'type' => BalanceTransactionType::Charge, 'minor' => 31_500],
    ]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('type'))->toBe('fx_difference');

    // És a zárást ugyanúgy megállítja, mint bármelyik másik nyitott tétel: a
    // „devizás, majd kimagyarázza magát" az, ahogy egy valódi hiány elvész.
    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))->toThrow(MonthNotReconciled::class);
});

it('az eltűnt eltérés lezáródik, de nem törlődik', function () {
    // A hiányzó esemény megérkezett — a különbözet elmúlt. Törölve a findings
    // tábla üríthető lenne a napi jobbal, és semmit nem bizonyítana; lezárva
    // viszont visszaolvasható, hogy volt és mikor múlt el.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open');

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toBe([])
        ->and(DB::table('reconciliation_items')->count())->toBe(1)
        ->and(DB::table('reconciliation_items')->value('state'))->toBe('resolved');

    // És ilyenkor a hónap zárható.
    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a visszatérő eltérés újra nyílik, nem marad lezárva', function () {
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);
    reconciler()->run($this->from, $this->until, $this->huf);

    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('resolved');

    // A rögzítésünk visszavonódott (sztornó, hibás javítás) — a kérdés újra él.
    our_movements([]);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open')
        ->and(DB::table('reconciliation_items')->count())->toBe(1);
});

it('a megmagyarázott tétel akkor is megmarad, ha az eltérés utóbb elmúlik', function () {
    // Az előző teszt azt méri, hogy egy MEGLÉVŐ eltérés magyarázata túléli az
    // újrafuttatást. Ez a másik fele: a magyarázat után az adat is utolérte
    // magát. A sor ilyenkor sem válik „lezárttá" — a magyarázat maga a
    // rekord, és egy lezárt sor a kényszer szerint nem hordozhat magyarázatot,
    // tehát az átminősítés csendben eldobná, amit valaki leírt.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([]);
    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;
    reconciler()->explain($result->findings[0]->id, 'Késve könyvelt terhelés.', 'sso-anna');

    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('explained')
        ->and(DB::table('reconciliation_items')->value('explanation'))->toBe('Késve könyvelt terhelés.')
        ->and(DB::table('reconciliation_items')->value('explained_by'))->toBe('sso-anna');
});

it('a ledger összevetése nem hallgat arról, hogy még nem hivatalos', function () {
    // A spec az 1100 egyenlegéhez méri a szolgáltatót. A leképzés az M4.1-é,
    // tehát ma az 1100 mindig nulla — némán nullaként kezelve minden
    // tranzakció eltérés lenne, és a lista használhatatlan. Nem hallgatunk
    // róla: a ledger-oldal `null`, amíg a ledger nem hivatalos forrás.
    fake_provider_ledger([]);

    our_movements([]);

    expect(config('ventpay.live.ledger_authoritative'))->toBeFalse()
        ->and(reconciler()->run($this->from, $this->until, $this->huf)->result->ledgerTotal)->toBeNull();
});

it('a hónap nem zárható, amit soha nem rekonciliáltunk', function () {
    // Nulla nyitott tétel NEM ugyanaz az állítás, mint „a könyvek egyeznek" —
    // és egy szolgáltatói kimaradás mindkettőt előállítja. A napi job
    // szándékosan túléli a hibát és továbblép; enélkül az így kihagyott hónap
    // a semmire zárulna. Visszanyitni azóta LEHET (#33), de az egy ember
    // döntése, indokkal és névvel — nem az, amire egy kihagyott hónap
    // csendben támaszkodhat.
    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))->toThrow(MonthNotReconciled::class);

    expect(reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('a részben lefedett hónap sem zárható', function () {
    fake_provider_ledger([]);
    our_movements([]);

    // Csak március első napja.
    reconciler()->run(
        Carbon::parse('2026-03-01T00:00:00Z'),
        Carbon::parse('2026-03-02T00:00:00Z'),
        $this->huf,
    );

    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))->toThrow(MonthNotReconciled::class);
});

it('az elhasalt futás sort hagy — a negatív bizonyíték is bizonyíték', function () {
    fake_provider_ledger([]);
    our_movements([]);
    provider_unreachable();

    expect(fn () => reconciler()->run($this->from, $this->until, $this->huf))->toThrow(GatewayCallFailed::class);

    /** @var object{state: string, failure_reason: string} $run */
    $run = DB::table('reconciliation_runs')->first();

    expect($run->state)->toBe('failed')
        ->and($run->failure_reason)->not->toBeEmpty();

    // És az elhasalt futás nem fedi le a hónapot.
    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))->toThrow(MonthNotReconciled::class);
});

it('egy KÉSŐBBI kimaradás nem veszi vissza a már elvégzett összevetést', function () {
    // A lefedettség befejezett futásokat számol. Egy átmeneti szolgáltatói
    // kimaradás rögzíti magát, de nem írhatja vissza `failed`-re azt az
    // ablakot, amit egyszer már összevetettünk — különben egy már
    // rekonciliált hónap zárhatatlanná válna, amíg valaki újra nem futtatja,
    // és a kimaradás a szolgáltatóé, nem a könyveké.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_runs')->value('state'))->toBe('completed');

    provider_unreachable();

    expect(fn () => reconciler()->run($this->from, $this->until, $this->huf))
        ->toThrow(GatewayCallFailed::class);

    /** @var object{state: string, failure_reason: ?string} $run */
    $run = DB::table('reconciliation_runs')->first();

    expect($run->state)->toBe('completed')
        // A kimaradás nyoma megmarad.
        ->and($run->failure_reason)->not->toBeNull();

    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a megmagyarázott tétel ÚJRA NYÍLIK, ha az összeg megváltozik', function () {
    // Egy magyarázat egy SZÁMRA szól. Állva hagyva egy másik szám fölött egy
    // egyforintos kerekítésre adott mondat lefedne félmilliót is.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_100, 'fee' => 0],
    ]);
    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;
    reconciler()->explain($result->findings[0]->id, 'Kerekítés.', 'sso-anna');

    expect(DB::table('reconciliation_items')->value('state'))->toBe('explained');

    // Ugyanaz a tranzakció, sokkal nagyobb eltéréssel.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 8_100_000, 'fee' => 0],
    ]);
    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open')
        ->and(DB::table('reconciliation_items')->value('explanation'))->toBeNull()
        ->and((int) DB::table('reconciliation_items')->value('amount_minor'))->toBe(50_000);

    expect(fn () => reconciler()->close(2026, 3, 'sso-bertold'))->toThrow(MonthNotReconciled::class);
});

it('UGYANARRA a hivatkozásra szóló két mozgás két tétel marad', function () {
    // Ez az eset, ahol egyedül a szolgáltató saját mozgás-azonosítója
    // különböztet: egy részletekben terhelt fizetés két sort hagy a
    // szolgáltató könyvén, MINDKETTŐ ugyanarra a `pi_…`-re. Csak a
    // forrás-hivatkozásra kulcsolva egyetlen sorrá olvadnának, az utoljára
    // írt különbözettel — a másik nyomtalanul eltűnne.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 2_000_000, 'fee' => 0],
        ['id' => 'txn_2', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 1_100_000, 'fee' => 0],
    ]);
    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(2)
        ->and(DB::table('reconciliation_items')->count())->toBe(2)
        ->and(DB::table('reconciliation_items')->orderBy('provider_reference')->pluck('provider_reference')->all())
        ->toBe(['txn_1', 'txn_2']);
});

it('a terhelés és a visszatérítése két külön tétel marad', function () {
    // Mindkettő ugyanarra a terhelésre mutat a szolgáltatónál. Csak a
    // forrás-hivatkozásra kulcsolva EGY sorrá olvadnának, az utoljára írt
    // különbözettel, és a másik nyomtalanul eltűnne.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ['id' => 'txn_2', 'source' => 're_1', 'type' => 'refund', 'gross' => -1_000_000, 'fee' => 0],
    ]);
    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect($result->findings)->toHaveCount(2)
        ->and(DB::table('reconciliation_items')->count())->toBe(2);
});

it('egy MÁSIK nyitott tétel új riadót ad, nem csendet', function () {
    // A tételek SZÁMÁRA deduplikálva: az a nap, amikor egyet megmagyaráznak és
    // egy másik keletkezik, ugyanazt a kulcsot adná, mint az előző — és az új
    // eltérésről senki nem hallana.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);
    our_movements([]);

    $first = reconciler()->run($this->from, $this->until, $this->huf)->result;

    expect(DB::table('outbox_events')->where('name', 'reconciliation.items_open')->count())->toBe(1);

    reconciler()->explain($first->findings[0]->id, 'Késve könyvelt.', 'sso-anna');

    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ['id' => 'txn_2', 'source' => 'pi_2', 'type' => 'charge', 'gross' => 1_000_000, 'fee' => 0],
    ]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('outbox_events')->where('name', 'reconciliation.items_open')->count())->toBe(2);
});

it('lezárt hónapba nem ír új tételt egy későbbi futás', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    // A zárás azt mondja ki, hogy azok a számok véglegesek. Egy friss nyitott
    // tétel utólag olyan hónapot hagyna, ami egyszerre zárt és
    // rekonciliálatlan — és nincs mód megmondani, melyik igaz.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);
    our_movements([]);

    expect(fn () => reconciler()->run($this->from, $this->until, $this->huf))
        ->toThrow(InvalidArgumentException::class);
});

it('jövőbeli hónap nem zárható', function () {
    expect(fn () => reconciler()->close(2027, 1, 'sso-anna'))->toThrow(InvalidArgumentException::class);
});

it('a helyi hónap PEREMÉT is fedni kell — egy UTC-napnyi lyuk megállítja a zárást', function () {
    // A reviewer esete, pontosan: egy Europe/Budapest bérlő helyi áprilisa a
    // UTC 03-31 22:00-kor kezdődik. Ha az az éjszaka elhasal, a helyi április
    // első két órájára nincs befejezett futás — és mivel a zárás
    // visszafordíthatatlan, ezt el kell kapni. Napcímkére kerekítve az a két
    // óra láthatatlan: a 04-01Z-kor kezdődő futás „lefedi a 04-01-et".
    // Április már véget ért: egy le nem zárult hónap nem zárható.
    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    fake_provider_ledger([]);
    our_movements([]);

    // Április MINDEN UTC-napja, kivéve a 03-31-et.
    reconciler()->run(
        Carbon::parse('2026-04-01T00:00:00Z'),
        Carbon::parse('2026-05-01T00:00:00Z'),
        $this->huf,
    );

    expect(fn () => reconciler()->close(2026, 4, 'sso-anna'))->toThrow(MonthNotReconciled::class);

    // A hiányzó nappal együtt viszont zárható.
    reconciler()->run(
        Carbon::parse('2026-03-31T00:00:00Z'),
        Carbon::parse('2026-04-01T00:00:00Z'),
        $this->huf,
    );

    reconciler()->close(2026, 4, 'sso-anna');

    expect(reconciler()->isClosed(2026, 4))->toBeTrue();
});

it('a hónap a BÉRLŐ naptára szerint zárul, nem az UTC-é', function () {
    // Minden más határ a bérlő zónájában számolódik. UTC-ben számolva a
    // „március" a helyi április első két óráját hordozná, a helyi március
    // első kettőt pedig kihagyná — egy 2026-04-01 01:00 budapesti eltérés a
    // MÁRCIUSI zárást akasztaná meg, és az áprilisiban sosem jelenne meg.
    expect($this->tenant->timezone)->toBe('Europe/Budapest');

    fake_provider_ledger([]);
    our_movements([]);

    // Március, a bérlő naptára szerint: 2026-02-28 23:00Z-től 2026-03-31 22:00Z-ig.
    reconciler()->run(
        Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );

    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a devizás fizetés EGY futásba számít, nem kettőbe', function () {
    // A vevőt euróban terhelték, a szolgáltató forintban számolt el. A
    // megjelenítési ÉS az elszámolási devizára is illesztve ugyanaz a fizetés
    // két futásba esne: az euróban a rögzítésünk állna mozgás nélkül
    // (`unknown_transaction`), a forintban a mozgás rögzítés nélkül
    // (`missing_event`) — egy helyes fizetésre két nyitott tétel, mindkettőt
    // embernek kell kimagyaráznia egy visszafordíthatatlan zárás előtt.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => false,
        'data' => [[
            'id' => 'txn_fx',
            'object' => 'balance_transaction',
            'type' => 'charge',
            'amount' => 3_100_000,
            'fee' => 0,
            'net' => 3_100_000,
            'currency' => 'huf',
            'created' => Carbon::parse('2026-03-15T10:00:00Z')->getTimestamp(),
            'source' => [
                'id' => 'ch_fx',
                'object' => 'charge',
                'payment_intent' => 'pi_fx',
                'currency' => 'eur',
                'amount' => 7_900,
            ],
        ]],
    ])]);

    owned_by_tenant(['pi_fx']);

    // A FORINT futás nem látja: a vevőt nem forintban terhelték.
    our_movements([]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->result->findings)->toBe([]);

    // És a szolgáltatótól deviza-szűrő NÉLKÜL kérünk. A szűrője az
    // ELSZÁMOLÁSI devizára szól, a keresett mozgás viszont abban van, amiben
    // a vevőt terhelték — `currency=eur`-ral ez a sor láthatatlan lenne, és a
    // forint futásban bukkanna fel, ahol semmi nem párosul hozzá.
    Http::assertSent(fn ($request): bool => ! str_contains($request->url(), 'currency='));
});

it('a devizás eltérés az EURÓ futásban jelenik meg, a megjelenítési összeghez mérve', function () {
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => false,
        'data' => [[
            'id' => 'txn_fx',
            'object' => 'balance_transaction',
            'type' => 'charge',
            'amount' => 3_100_000,
            'fee' => 0,
            'net' => 3_100_000,
            'currency' => 'huf',
            'created' => Carbon::parse('2026-03-15T10:00:00Z')->getTimestamp(),
            'source' => [
                'id' => 'ch_fx',
                'object' => 'charge',
                'payment_intent' => 'pi_fx',
                'currency' => 'eur',
                'amount' => 7_900,
            ],
        ]],
    ])]);

    owned_by_tenant(['pi_fx']);

    $eur = new Currency('EUR', 2);

    app()->forgetInstance(Reconciliation::class);
    app()->instance(SettledMovements::class, new class($eur) implements SettledMovements
    {
        public function __construct(private readonly Currency $eur) {}

        public function currenciesUsed(): array
        {
            return [$this->eur];
        }

        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
            if ($currency->code !== 'EUR') {
                return [];
            }

            return [new SettledMovement(
                gatewayReference: 'pi_fx',
                type: BalanceTransactionType::Charge,
                // A vevő 78,00 €-t fizetett a mi könyvünk szerint, a
                // szolgáltató 79,00 €-t mond.
                amount: Money::of(7_800, $this->eur),
                occurredAt: Carbon::parse('2026-03-15T10:00:00Z'),
            )];
        }
    });

    $result = reconciler()->run($this->from, $this->until, $eur)->result;

    expect($result->findings)->toHaveCount(1)
        // Devizás, tehát saját típus: a kérdés az, hogy az árfolyam
        // magyarázza-e, és azt csak ember mondhatja meg.
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::FxDifference)
        ->and($result->findings[0]->difference->amountMinor)->toBe(100)
        ->and($result->findings[0]->difference->currency->code)->toBe('EUR');
});

it('a vita a MEGNYITÁS napján párosul, a megnyerése a sajátján', function () {
    // Ugyanaz a `dp_…` KÉT mozgás: a szolgáltató a megnyitáskor levon, a
    // megnyeréskor visszaad. Csak a hivatkozásra párosítva a második némán
    // felülírná az elsőt, és az egyik oldal mindig eltérésként maradna.
    fake_provider_ledger([
        ['id' => 'txn_d', 'source' => 'dp_1', 'type' => 'adjustment', 'gross' => -3_100_000, 'fee' => 0],
        ['id' => 'txn_r', 'source' => 'dp_1', 'type' => 'adjustment', 'gross' => 3_100_000, 'fee' => 0],
    ]);

    our_movements([
        ['reference' => 'dp_1', 'type' => BalanceTransactionType::Dispute, 'minor' => -31_000],
        ['reference' => 'dp_1', 'type' => BalanceTransactionType::DisputeReversal, 'minor' => 31_000],
    ]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->result->findings)->toBe([]);
});

it('a fizetés nélküli bérlő hónapja is zárható', function () {
    // A napi futás csak a HASZNÁLT devizákra megy. Üres halmaznál futás sem
    // keletkezne, a zárás pedig a hónap minden napját hiányzónak jelentené —
    // egy frissen felvett bérlő soha egyetlen hónapot sem tudna lezárni.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a szolgáltató könyvét ablakonként EGYSZER lapozza végig, nem devizánként', function () {
    // A könyv a platformé, tehát minden bérlő és minden deviza ugyanazt a
    // listát kapná. Futásonként újrakérve 200 bérlő × 2 deviza × 50 oldal
    // húszezer kérés éjszakánként, egy 100/s olvasási plafon ellen — a job
    // saját magát fojtja meg, a 429 olvashatatlan válasz lesz, az ablak
    // `failed`, és a hónap nem zárható, amíg valaki kézzel újra nem futtatja.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);
    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);

    $reconciler = reconciler();
    $reconciler->run($this->from, $this->until, $this->huf);

    $afterFirst = count(Http::recorded());

    // Ugyanaz az ablak, másik deviza — ugyanaz a lista.
    $reconciler->run($this->from, $this->until, new Currency('EUR', 2));

    expect(count(Http::recorded()))->toBe($afterFirst);
});

it('a lefedettségi hiba megmondja, hiányzó vagy BUKOTT futás-e', function () {
    // A kettő más választ kíván az üzemeltetőtől: a bukottat újra kell
    // futtatni, a hiányzót megvárni.
    fake_provider_ledger([]);
    our_movements([]);
    provider_unreachable();

    expect(fn () => reconciler()->run($this->from, $this->until, $this->huf))->toThrow(GatewayCallFailed::class);

    try {
        reconciler()->close(2026, 3, 'sso-anna');
        expect(false)->toBeTrue('a zárásnak el kellett volna buknia');
    } catch (MonthNotReconciled $e) {
        expect($e->getMessage())->toContain('a run failed there');
    }
});

it('az olvashatatlan mozgás nevesítve van, és nem állítja meg a futást', function () {
    // A könyv a platformé: egy ismeretlen alakú sor kivétellel MINDEN bérlő
    // rekonciliációját megállítaná, és senki hónapja nem zárulna, amíg valaki
    // adapter-javítást nem szállít. Egy megnevezett sor kisebb baj, mint egy
    // hónap, ami nem zárható.
    Http::fake(['api.stripe.com/v1/balance_transactions*' => Http::response([
        'object' => 'list',
        'has_more' => false,
        'data' => [
            ['id' => 'txn_ismeretlen', 'object' => 'balance_transaction', 'type' => 'charge', 'currency' => 'huf'],
            ['id' => 'txn_jo', 'object' => 'balance_transaction', 'type' => 'charge', 'amount' => 3_100_000,
                'fee' => 0, 'net' => 3_100_000, 'currency' => 'huf', 'created' => 1_772_409_600,
                'source' => ['id' => 'ch_1', 'object' => 'charge', 'payment_intent' => 'pi_1']],
        ],
    ])]);

    owned_by_tenant(['pi_1']);
    our_movements([['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000]]);

    $outcome = reconciler()->run($this->from, $this->until, $this->huf);

    expect($outcome->diagnostics->unreadable)->toBe(['txn_ismeretlen'])
        // A többi sor összevetve: a futás lefutott, a hónap zárható marad.
        ->and($outcome->result->findings)->toBe([]);

    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a JÖVŐBE nyúló ablak futása nem számít lefedésnek', function () {
    // A hibaüzenet maga küldi az üzemeltetőt a `--from`/`--until` felé, és a
    // kézenfekvő reakció az ÉPPEN FUTÓ hónap újrafuttatása. Az a futás
    // befejeződik (a szolgáltató visszaadja, ami addig létezik), és
    // lefedésnek számítva a hónap olyan napokra zárulna, amiket fizikailag
    // senki nem hasonlított össze. A zárás visszafordíthatatlan.
    fake_provider_ledger([]);
    our_movements([]);

    // Március 15-én lefuttatva a teljes márciusra.
    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:00Z'));

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_runs')->value('state'))->toBe('completed');

    // Április 2-án a zárás nem fogadja el: a futás olyan időre kezeskedett,
    // ami akkor még nem telt el.
    Carbon::setTestNow(Carbon::parse('2026-04-02T09:00:00Z'));

    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))->toThrow(MonthNotReconciled::class);
});

/**
 * A ZÁRÁS VISSZANYITÁSA — HUMAN-QUEUE #33, tulajdonosi döntés 2026-09-19.
 *
 * A zárás eddig egyirányú volt, és szándékosan: az `accounting_periods` táblán
 * az alkalmazás-szerepnek nincs `update` és nincs `delete` joga, tehát egy
 * tévesen lezárt hónapot semmi nem tudott visszavenni. Ez a fegyelem helyes
 * volt, a hiánya viszont nem: egy hónap, amit egy elgépelt parancs vagy egy
 * félreértett riport zárt le, örökre zárva maradt, és a következő hónapok
 * rekonciliációja egy hamis végpontra épült volna.
 *
 * A tulajdonos megadta a jogosultságot. Amit NEM adott meg, az az UPDATE-tel
 * visszanyitható zárás: a visszanyitás **saját nyomot hagy**, indokkal és
 * névvel, és a lezárás sora ott marad — nem törlődik, nem íródik felül. Aki a
 * könyvet olvassa, azt látja, hogy a hónapot lezárták, majd valaki, valamiért,
 * visszanyitotta.
 */
it('a VISSZANYITOTT hónap megint nyitott — és a futás megint beleírhat', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();

    reconciler()->reopen(2026, 3, 'A márciusi zárás egy elgépelt hónapszámmal ment el.', 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeFalse();

    // És a futás megint beleírhat — ez az egész visszanyitás értelme.
    fake_provider_ledger([
        ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
    ]);
    our_movements([]);

    expect(fn () => reconciler()->run($this->from, $this->until, $this->huf))->not->toThrow(Throwable::class);
});

it('a LEZÁRÁS SORA megmarad — a visszanyitás nem törli a nyomot', function () {
    // Nem `delete`, és nem is felülírás: aki a könyvet olvassa, azt lássa,
    // hogy a hónapot lezárták, majd valaki, valamiért, visszanyitotta. Egy
    // eltüntetett zárás egy meg nem történt döntés.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');
    reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    $row = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->first();

    expect($row)->not->toBeNull()
        ->and($row->closed_by)->toBe('sso-anna')
        ->and($row->closed_at)->not->toBeNull()
        ->and($row->reopened_by)->toBe('sso-bela')
        ->and($row->reopen_reason)->toBe('Téves zárás')
        ->and($row->reopened_at)->not->toBeNull();
});

it('a visszanyitott hónap ÚJRA ZÁRHATÓ — és megint teljes lefedettséget kíván', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');
    reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');
    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue()
        // KÉT sor: a zárás történetét a második nem írja felül.
        ->and(DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->count())->toBe(2);
});

it('a MÁSODIK visszanyitás ugyanarra a zárásra nem megy át', function () {
    // Egy megtörtént visszanyitás nem történik meg még egyszer. Az időpontja
    // átírva a nyom hazudna arról, mikor nyílt meg a hónap.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');
    reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    expect(fn () => reconciler()->reopen(2026, 3, 'Mégegyszer', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class);
});

it('NYITOTT hónapot nem lehet visszanyitni', function () {
    expect(fn () => reconciler()->reopen(2026, 3, 'Nincs mit', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, 'not closed');
});

it('INDOK vagy NÉV nélkül nincs visszanyitás', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    expect(fn () => reconciler()->reopen(2026, 3, '   ', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class, 'reason')
        ->and(fn () => reconciler()->reopen(2026, 3, 'Ok', '  '))
        ->toThrow(InvalidArgumentException::class, 'who');
});

it('a visszanyitás AUDITBA kerül, indokkal és névvel', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');
    reconciler()->reopen(2026, 3, 'A márciusi zárás egy elgépelt hónapszámmal ment el.', 'sso-bela');

    $row = DB::table('audit_logs')
        ->where('action', 'accounting_period.reopened')
        ->where('resource_id', '2026-03')
        ->first();

    expect($row)->not->toBeNull();

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true, flags: JSON_THROW_ON_ERROR);

    expect($changes['reopened_by'])->toBe('sso-bela')
        ->and($changes['reason'])->toBe('A márciusi zárás egy elgépelt hónapszámmal ment el.');
});

it('KÉSŐBBI lezárt hónap mellett nem nyitható vissza egy korábbi', function () {
    // Április zárása azt állítja, hogy március végleges. Márciust alóla
    // kihúzva április egy olyan végponton állna, ami már nem áll — és a
    // rendszerben semmi nem mondaná meg, hogy áprilist újra kellene nézni.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    Carbon::setTestNow(Carbon::parse('2026-05-02T09:00:00Z'));

    reconciler()->run(
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        $this->huf,
    );
    reconciler()->close(2026, 4, 'sso-anna');

    expect(fn () => reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela'))
        ->toThrow(InvalidArgumentException::class, '2026-04');
});

it('a PARANCS visszanyit, és kimondja, amit a következő zárás kérni fog', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    $this->artisan('ventpay:reopen-period', [
        'tenant' => $this->tenant->id,
        'year' => 2026,
        'month' => 3,
        '--reason' => 'A márciusi zárás egy elgépelt hónapszámmal ment el.',
        '--operator' => 'sso-bela',
    ])
        ->expectsOutputToContain('2026-03 is open again')
        // A második fele a döntésnek, kimondva: a visszanyitás nem csak
        // megnyit, hanem a következő zárás árát is visszaállítja.
        ->expectsOutputToContain('full coverage')
        ->assertSuccessful();

    expect(reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('a PARANCS indok vagy név nélkül MEGÁLL, és nem nyit vissza semmit', function () {
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    $this->artisan('ventpay:reopen-period', [
        'tenant' => $this->tenant->id, 'year' => 2026, 'month' => 3, '--operator' => 'sso-bela',
    ])->assertFailed();

    $this->artisan('ventpay:reopen-period', [
        'tenant' => $this->tenant->id, 'year' => 2026, 'month' => 3, '--reason' => 'Ok',
    ])->assertFailed();

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a ZÁRÁS MAGA nem szerkeszthető — csak a visszanyitás három oszlopa mozdul', function () {
    // Ez az oszlopszintű `grant` lényege, és ezért nem elég a szolgáltatás
    // fegyelme: a `closed_at`, a `closed_by`, az év és a hónap az alkalmazás
    // szerepe számára elérhetetlen marad, tehát egy alkalmazáshiba sem tudja
    // elmozdítani őket. A visszanyitás nem „szerkeszthető zárás".
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    foreach (['closed_by' => 'sso-valaki', 'closed_at' => '2001-01-01T00:00:00+00:00', 'month' => 4] as $column => $value) {
        DB::statement('savepoint before_edit');

        try {
            expect(fn () => DB::table('accounting_periods')->where('id', $id)->update([$column => $value]))
                ->toThrow(QueryException::class, 'permission');
        } finally {
            DB::statement('rollback to savepoint before_edit');
        }
    }

    // És törölni sem lehet: egy eltüntetett zárás egy meg nem történt döntés.
    expect(fn () => DB::table('accounting_periods')->where('id', $id)->delete())
        ->toThrow(QueryException::class, 'permission');
});

it('a MÁSODIK visszanyitást az ADATBÁZIS is visszautasítja, nem csak a szolgáltatás', function () {
    // A szolgáltatás feltételes UPDATE-tel véd, ami egy versenyhelyzetben
    // elég; a trigger az, ami egy nyers írásra is megszólal, és ami azt
    // mondja ki, hogy a visszanyitás PILLANATA nem mozdul. Az az időpont
    // mondja meg, mikortól írhattak megint a futások a hónapba.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');
    reconciler()->reopen(2026, 3, 'Téves zárás', 'sso-bela');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    expect(fn () => DB::table('accounting_periods')->where('id', $id)->update([
        'reopened_at' => now()->addDay(),
    ]))->toThrow(QueryException::class, 'already been reopened');
});

it('a FÉL visszanyitás nem írható be — a három oszlop együtt mozdul', function () {
    // Egy időpont név és indok nélkül olyan hónapot hagyna, ami nyitva van és
    // senki nem nyitotta ki.
    fake_provider_ledger([]);
    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->close(2026, 3, 'sso-anna');

    $id = DB::table('accounting_periods')->where('year', 2026)->where('month', 3)->value('id');

    expect(fn () => DB::table('accounting_periods')->where('id', $id)->update([
        'reopened_at' => now(),
    ]))->toThrow(QueryException::class, 'reopened_consistently');
});

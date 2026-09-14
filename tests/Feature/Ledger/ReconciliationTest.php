<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Reconciliation\MonthNotReconciled;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationItemType;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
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
    $this->from = Carbon::parse('2026-03-01T00:00:00Z');
    $this->until = Carbon::parse('2026-04-01T00:00:00Z');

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
            'source' => $row['source'],
        ], $rows),
    ];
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

        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
            ['id' => 'txn_2', 'source' => 're_1', 'type' => 'refund', 'gross' => -1_000_000, 'fee' => 0],
        ])),
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
        ['reference' => 're_1', 'type' => BalanceTransactionType::Refund, 'minor' => -10_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toBe([])
        ->and($result->balances())->toBeTrue()
        // A számok nélkül egy „nulla eltérés" megkülönböztethetetlen attól,
        // hogy semmit nem hasonlítottunk össze.
        ->and($result->providerTotal->amountMinor)->toBe(21_000)
        ->and($result->recordedTotal->amountMinor)->toBe(21_000);
});

it('a szolgáltatónál megvan, nálunk nincs → missing_event', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
        ])),
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::MissingEvent)
        ->and($result->findings[0]->externalReference)->toBe('pi_ismeretlen')
        ->and($result->findings[0]->internalReference)->toBeNull()
        // Pénz mozdult, és nem vettük észre — a teljes összeg az eltérés.
        ->and($result->findings[0]->difference->amountMinor)->toBe(31_000);
});

it('nálunk megvan, a szolgáltatónál nincs → unknown_transaction', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([])),
    ]);

    our_movements([
        ['reference' => 'pi_csak_nalunk', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::UnknownTransaction)
        ->and($result->findings[0]->internalReference)->toBe('pi_csak_nalunk')
        ->and($result->findings[0]->externalReference)->toBeNull()
        // Negatív: a szolgáltatónál ennyivel KEVESEBB van, mint nálunk.
        ->and($result->findings[0]->difference->amountMinor)->toBe(-31_000);
});

it('mindkettőnél megvan, más összeggel → amount_mismatch, a különbözet Money-ban', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 30_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 90_000],
        ])),
    ]);

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->findings)->toBe([]);
});

it('a kifizetés nem hiányzó esemény — nincs mögötte fizetés', function () {
    // Egy payout a szolgáltató egyenlegéről a bankunkba megy; nálunk nincs és
    // nem is lehet hozzá fizetés. Eltérésként jelentve minden hónap tele lenne
    // hamis tételekkel.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_p', 'source' => 'po_1', 'type' => 'payout', 'gross' => -2_000_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    expect(reconciler()->run($this->from, $this->until, $this->huf)->findings)->toBe([]);
});

it('az eltérés sort kap, nyitott állapotban', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);

    expect(fn () => reconciler()->close(2026, 3, 'sso-anna'))
        ->toThrow(MonthNotReconciled::class);

    expect(reconciler()->isClosed(2026, 3))->toBeFalse();
});

it('megmagyarázva viszont zárható — és a magyarázat egy emberé', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect(fn () => reconciler()->explain($result->findings[0]->id, '   ', 'sso-anna'))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open');
});

it('a zárás nem simítja el az eltérést korrekciós tétellel', function () {
    // A packet egyetlen tiltása. Egy ellentételező tétel, amit az ír, ami az
    // eltérést találta, semmit nem magyaráz — csak elveszi a nyomát.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->explain($result->findings[0]->id, 'Átvezetve kézzel.', 'sso-anna');
    reconciler()->close(2026, 3, 'sso-bertold');

    expect(DB::table('journal_entries')->count())->toBe(0);
});

it('a napi futás kétszer ugyanarra az ablakra egy sort hagy, nem kettőt', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    reconciler()->run($this->from, $this->until, $this->huf);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_runs')->count())->toBe(1)
        ->and(DB::table('reconciliation_items')->count())->toBe(1);
});

it('a magyarázat túléli az újrafuttatást', function () {
    // Enélkül a napi job minden éjjel eltörölné, amit egy ember aznap leírt.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_ismeretlen', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);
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

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
        ['reference' => 'pi_2', 'type' => BalanceTransactionType::Charge, 'minor' => 10_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toBe([])
        ->and($result->providerTotal->amountMinor)->toBe(41_000);
});

it('devizás eltérés árfolyam miatt → fx_difference, külön kezelve', function () {
    // A vevőt euróban terhelték, a szolgáltató forintban számolt el. A két
    // szám ELTÉRÉSE nem hiba, hanem a lényeg — ezért van saját típusa: a
    // kérdés az, hogy az árfolyam magyarázza-e, és azt csak ember mondhatja
    // meg. Az `amount_mismatch`-be keverve minden devizás tranzakció úgy
    // nézne ki, mint egy elrontott összeg.
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response([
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
                'source' => ['id' => 'ch_fx', 'payment_intent' => 'pi_fx', 'currency' => 'eur', 'amount' => 7_900],
            ]],
        ]),
    ]);

    our_movements([
        ['reference' => 'pi_fx', 'type' => BalanceTransactionType::Charge, 'minor' => 31_500],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->type)->toBe(ReconciliationItemType::FxDifference)
        ->and($result->findings[0]->externalReference)->toBe('pi_fx')
        ->and($result->findings[0]->internalReference)->toBe('pi_fx')
        // A különbözet egész minor unit, semmi nem szorzott árfolyammal.
        ->and($result->findings[0]->difference->amountMinor)->toBe(-500);
});

it('a devizás eltérés nem keveredik az összeg-eltéréssel a zárásnál sem', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response([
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
                'source' => ['id' => 'ch_fx', 'payment_intent' => 'pi_fx', 'currency' => 'eur', 'amount' => 7_900],
            ]],
        ]),
    ]);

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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);
    reconciler()->run($this->from, $this->until, $this->huf);

    expect(DB::table('reconciliation_items')->value('state'))->toBe('open');

    our_movements([
        ['reference' => 'pi_1', 'type' => BalanceTransactionType::Charge, 'minor' => 31_000],
    ]);

    $result = reconciler()->run($this->from, $this->until, $this->huf);

    expect($result->findings)->toBe([])
        ->and(DB::table('reconciliation_items')->count())->toBe(1)
        ->and(DB::table('reconciliation_items')->value('state'))->toBe('resolved');

    // És ilyenkor a hónap zárható.
    reconciler()->close(2026, 3, 'sso-anna');

    expect(reconciler()->isClosed(2026, 3))->toBeTrue();
});

it('a visszatérő eltérés újra nyílik, nem marad lezárva', function () {
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([
            ['id' => 'txn_1', 'source' => 'pi_1', 'type' => 'charge', 'gross' => 3_100_000, 'fee' => 0],
        ])),
    ]);

    our_movements([]);
    $result = reconciler()->run($this->from, $this->until, $this->huf);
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
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response(stripe_balance_page([])),
    ]);

    our_movements([]);

    expect(config('ventpay.live.ledger_authoritative'))->toBeFalse()
        ->and(reconciler()->run($this->from, $this->until, $this->huf)->ledgerTotal)->toBeNull();
});

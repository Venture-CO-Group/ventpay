<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/**
 * The refresh runs in an owner-owned SECURITY DEFINER function — only the
 * owner of a materialized view may refresh it — called by the application
 * role, in its own session. So these tests commit rather
 * than roll back: a rolled-back transaction is invisible to that session, and
 * the locks it holds would make the refresh wait for it forever.
 *
 * The fixtures go in through LedgerPoster on the application connection, which
 * is the path production takes, and every isolation assertion reads back the
 * same way. Only the refresh itself is the owner's.
 */
beforeEach(function () {
    $this->useCommittedSchema();

    $this->context = app(TenantContext::class);
    $this->ledger = app(Ledger::class);
    $this->balances = app(LedgerBalances::class);
    $this->owner = DB::connection('pgsql_owner');

    $this->alpha = Tenant::create([
        'slug' => 'alpha-'.Str::random(6), 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    $this->beta = Tenant::create([
        'slug' => 'beta-'.Str::random(6), 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    $this->context->bind($this->alpha->id, Mode::Test);
});

afterEach(function () {
    $this->clearCommittedData();
});

/**
 * @param  list<array{account: string, debit?: int, credit?: int, huf?: int}>  $lines
 */
function post_balanced(array $lines, string $currency = 'HUF'): void
{
    $money = new Currency($currency, $currency === 'HUF' ? 0 : 2);
    $huf = new Currency('HUF', 0);

    $drafts = array_map(function (array $line) use ($money, $huf): JournalLineDraft {
        $minor = $line['debit'] ?? $line['credit'] ?? 0;
        $amount = Money::of($minor, $money);
        $equivalent = Money::of($line['huf'] ?? $minor, $huf);

        return isset($line['debit'])
            ? JournalLineDraft::debit($line['account'], $amount, $equivalent)
            : JournalLineDraft::credit($line['account'], $amount, $equivalent);
    }, $lines);

    test()->ledger->post(new JournalEntryDraft(
        description: 'balances fixture',
        currency: $money,
        lines: $drafts,
    ));
}

function refresh_balances(array $options = []): int
{
    return test()->artisan('ventpay:refresh-ledger-balances', $options)->run();
}

it('a nézet a frissítés után a tételek összegzését adja', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 12_700],
        ['account' => '4100', 'credit' => 10_000],
        ['account' => '2100', 'credit' => 2_700],
    ]);

    post_balanced([
        ['account' => '1100', 'debit' => 12_700],
        ['account' => '1200', 'credit' => 12_700],
    ]);

    expect(refresh_balances())->toBe(0);

    $rows = DB::table('ledger_balances')->orderBy('account_code')->get()->keyBy('account_code');

    expect($rows)->toHaveCount(4)
        // 1200: tartozik 12 700, követel 12 700.
        ->and((int) $rows['1200']->balance_minor)->toBe(0)
        ->and((int) $rows['1200']->debit_minor)->toBe(12_700)
        ->and((int) $rows['1200']->credit_minor)->toBe(12_700)
        ->and((int) $rows['4100']->balance_minor)->toBe(-10_000)
        ->and((int) $rows['2100']->balance_minor)->toBe(-2_700)
        ->and((int) $rows['1100']->balance_minor)->toBe(12_700)
        ->and((int) $rows['1200']->line_count)->toBe(2);
});

it('a nézet nem lát át a tenantok között', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    $this->context->runFor($this->beta->id, fn () => post_balanced([
        ['account' => '1200', 'debit' => 999_000],
        ['account' => '4100', 'credit' => 999_000],
    ]), Mode::Test);

    refresh_balances();

    // A snapshot mindkét tenant sorát tartalmazza — az izolációt a nézet adja.
    expect($this->owner->table('ledger_balances_snapshot')->count())->toBe(4);

    $alpha = DB::table('ledger_balances')->get();

    expect($alpha)->toHaveCount(2)
        ->and((int) $alpha->firstWhere('account_code', '1200')->balance_minor)->toBe(100);

    $this->context->bind($this->beta->id, Mode::Test);

    expect((int) DB::table('ledger_balances')->where('account_code', '1200')->value('balance_minor'))
        ->toBe(999_000);
});

it('tenant kötés nélkül a nézet egy sort sem ad', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    refresh_balances();
    $this->context->forget();

    // A materializált nézetre nem érvényes az RLS, ezért a szűrés a nézeten
    // van: kötés nélkül nem "minden sor", hanem egy sem.
    expect(DB::table('ledger_balances')->count())->toBe(0);
});

it('az alkalmazás role a snapshotot közvetlenül nem érheti el', function () {
    /** @var object{granted: bool} $granted */
    $granted = DB::selectOne(
        'select has_table_privilege(current_user, ?, ?) as granted',
        ['ledger_balances_snapshot', 'select']
    );

    expect($granted->granted)->toBeFalse('Az app role közvetlenül olvashatja a snapshotot')
        ->and(fn () => DB::select('select * from ledger_balances_snapshot'))
        ->toThrow(QueryException::class);
});

it('az alkalmazás role a nézetet nem írhatja és nem frissítheti', function () {
    expect(fn () => DB::statement('refresh materialized view ledger_balances_snapshot'))
        ->toThrow(QueryException::class);

    foreach (['insert', 'update', 'delete'] as $privilege) {
        /** @var object{granted: bool} $granted */
        $granted = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            ['ledger_balances', $privilege]
        );

        expect($granted->granted)->toBeFalse("A nézeten {$privilege} jog van");
    }
});

it('az ütemezett frissítés az ALKALMAZÁS szerepével fut, és mégis minden tenant tételét összegzi (HUMAN-QUEUE #11)', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    $this->context->bind($this->beta->id, Mode::Test);
    post_balanced([
        ['account' => '1200', 'debit' => 300],
        ['account' => '4100', 'credit' => 300],
    ]);

    // Élesben a scheduler az alkalmazás szerepe: a tulajdonos jelszava csak
    // az ops konténerben van. 2026-10-14 óta ezért minden frissítés elbukott.
    expect(refresh_balances(['--connection' => 'pgsql']))->toBe(0)
        ->and($this->owner->table('ledger_balances_snapshot')->where('account_code', '1200')->sum('debit_minor'))->toEqual(400)
        ->and($this->owner->table('ledger_balances_snapshot')->distinct()->count('tenant_id'))->toBe(2);
});

it('az alapértelmezett kapcsolat az alkalmazásé: a schedulernek nem kell a tulajdonos jelszava', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    DB::purge('pgsql_owner');

    expect(refresh_balances())->toBe(0)
        ->and(array_keys(DB::getConnections()))->not->toContain('pgsql_owner');
});

it('a frissítő függvény SECURITY DEFINER, rögzített search_path-szal, és csak az alkalmazás szerepe hívhatja', function () {
    /** @var object{definer: bool, config: string|null, public_exec: bool, app_exec: bool, returns_time_only: bool, owned_by_snapshot_owner: bool} $fn */
    $fn = $this->owner->selectOne(<<<'SQL'
        select p.prosecdef as definer,
               array_to_string(p.proconfig, ',') as config,
               has_function_privilege('public', p.oid, 'execute') as public_exec,
               has_function_privilege(?, p.oid, 'execute') as app_exec,
               p.prorettype = 'timestamptz'::regtype as returns_time_only,
               pg_get_userbyid(p.proowner) = (select pg_get_userbyid(relowner) from pg_class where oid = 'public.ledger_balances_snapshot'::regclass) as owned_by_snapshot_owner
          from pg_proc p join pg_namespace n on n.oid = p.pronamespace
         where n.nspname = 'public' and p.proname = 'refresh_ledger_balances_snapshot'
    SQL, [config('ventpay.tenancy.app_role')]);

    expect($fn)->not->toBeNull()
        ->and($fn->definer)->toBeTrue()
        ->and((string) $fn->config)->toContain('search_path=pg_catalog')
        ->and($fn->public_exec)->toBeFalse()
        ->and($fn->app_exec)->toBeTrue()
        ->and($fn->returns_time_only)->toBeTrue()
        ->and($fn->owned_by_snapshot_owner)->toBeTrue()
        ->and((string) $fn->config)->toContain('pg_temp');
});

it('a blokkoló frissítést (ACCESS EXCLUSIVE, minden riport áll) az alkalmazás szerepe nem kérheti', function () {
    expect(fn () => refresh_balances(['--blocking' => true]))->toThrow(QueryException::class, 'only the owner may run a blocking refresh')
        ->and(fn () => DB::selectOne('select refresh_ledger_balances_snapshot(true)'))->toThrow(QueryException::class);
});

it('egy futó frissítés mellett a második nem áll sorba: üres választ kap, és a parancs sikeresen kihagyja', function () {
    $this->owner->beginTransaction();
    $this->owner->selectOne("select pg_advisory_xact_lock(hashtext('ventpay.ledger_balances_snapshot'))");

    try {
        expect(DB::selectOne('select refresh_ledger_balances_snapshot(false) as at')->at)->toBeNull()
            ->and(refresh_balances())->toBe(0);
    } finally {
        $this->owner->rollBack();
    }
});

it('a blokkoló frissítés ugyanazt az eredményt adja', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 250],
        ['account' => '4100', 'credit' => 250],
    ]);

    expect(refresh_balances(['--blocking' => true, '--connection' => 'pgsql_owner']))->toBe(0)
        ->and((int) DB::table('ledger_balances')->where('account_code', '1200')->value('balance_minor'))
        ->toBe(250);
});

it('a devizás egyenleg mellett a HUF ellenérték külön áll', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 12_700, 'huf' => 5_080_000],
        ['account' => '4100', 'credit' => 12_700, 'huf' => 5_080_000],
    ], 'EUR');

    refresh_balances();

    $row = DB::table('ledger_balances')->where('account_code', '1200')->first();

    expect($row->currency)->toBe('EUR')
        ->and((int) $row->balance_minor)->toBe(12_700)
        ->and((int) $row->huf_balance_minor)->toBe(5_080_000);
});

it('a deviza szerint külön sor áll, nem összeadva', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    post_balanced([
        ['account' => '1200', 'debit' => 100, 'huf' => 40_000],
        ['account' => '4100', 'credit' => 100, 'huf' => 40_000],
    ], 'EUR');

    refresh_balances();

    // 100 HUF és 100 EUR nem 200 semmi: a devizák nem összegezhetők.
    $rows = DB::table('ledger_balances')->where('account_code', '1200')->orderBy('currency')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows[0]->currency)->toBe('EUR')
        ->and($rows[1]->currency)->toBe('HUF');
});

it('a read model a nézetből olvas, és Money-t ad', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 12_700],
        ['account' => '4100', 'credit' => 12_700],
    ]);

    refresh_balances();

    $balance = $this->balances->forAccount('1200', 'HUF');

    expect($balance)->not->toBeNull()
        ->and($balance->balance->amountMinor)->toBe(12_700)
        ->and($balance->balance->currency->code)->toBe('HUF')
        ->and($balance->hufBalance->amountMinor)->toBe(12_700)
        ->and($balance->lineCount)->toBe(1)
        ->and($balance->refreshedAt->toIso8601String())->not->toBeEmpty();
});

it('a read model minden számla egyenlegét vissza tudja adni', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    refresh_balances();

    $codes = array_map(fn (object $row): string => $row->accountCode, $this->balances->all());

    expect($codes)->toEqualCanonicalizing(['1200', '4100']);
});

it('a read model nem talált egyenlegre nullt ad, nem nulla összeget', function () {
    // Az „egyenleg nélküli számla" és a „nulla egyenlegű számla" két különböző
    // állítás, és egy riport csak akkor mondhatja ki a másodikat, ha tényleg az.
    expect($this->balances->forAccount('2300', 'HUF'))->toBeNull();
});

it('a read model kimondja, hogy az adat mikori és hogy nem hivatalos', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    refresh_balances();

    // A materializált nézet definíció szerint elavult, a ledger pedig a
    // kapcsoló hamis állásában nem hivatalos forrás — a riportnak mindkettőt
    // ki kell mondania.
    expect($this->balances->refreshedAt())->not->toBeNull()
        ->and($this->balances->isProvisional())->toBeTrue();
});

it('az új tétel a frissítésig nem jelenik meg — az elavultság látszik', function () {
    post_balanced([
        ['account' => '1200', 'debit' => 100],
        ['account' => '4100', 'credit' => 100],
    ]);

    refresh_balances();

    post_balanced([
        ['account' => '1200', 'debit' => 900],
        ['account' => '4100', 'credit' => 900],
    ]);

    expect($this->balances->forAccount('1200', 'HUF')->balance->amountMinor)->toBe(100);

    refresh_balances();

    expect($this->balances->forAccount('1200', 'HUF')->balance->amountMinor)->toBe(1_000);
});

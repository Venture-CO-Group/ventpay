<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Ledger\Domain\AccountBalance;
use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\Contracts\LedgerBalances;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Ledger\Domain\Query\JournalPage;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ledger-képernyő (specifikáció 20.1, 8): számlatükör, egyenlegek, tételek,
 * lezárt hónapok. Csak olvasás — a rekonciliációs tételek megmagyarázása írás,
 * és a felülbírálással együtt külön csomag.
 *
 * `finance` szerepkör. Az egyenlegek egy materializált nézetből jönnek, amit
 * csak a tulajdonos frissíthet; a helyességüket a `LedgerBalancesTest` méri,
 * itt a megjelenítésük a tárgy — ezért dublőr.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'led-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->huf = new Currency('HUF', 0);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('finance');

    $this->balances = function (bool $provisional = true, ?Carbon $refreshed = null, bool $built = true, array $rows = []): void {
        $huf = $this->huf;
        $refreshed = $built ? ($refreshed ?? now()->subMinutes(5)) : null;
        app()->instance(LedgerBalances::class, new class($huf, $provisional, $refreshed, $rows) implements LedgerBalances
        {
            /** @param list<AccountBalance> $rows */
            public function __construct(private Currency $huf, private bool $provisional, private ?Carbon $refreshed, private array $rows) {}

            public function all(): array
            {
                if ($this->refreshed === null) {
                    return [];
                }

                if ($this->rows !== []) {
                    return $this->rows;
                }

                $at = Carbon::parse('2026-09-24 03:00:00');

                return [
                    new AccountBalance('1200', Money::of(12_700, $this->huf), Money::of(12_700, $this->huf), Money::of(12_700, $this->huf), Money::of(0, $this->huf), 1, $at),
                    new AccountBalance('4100', Money::of(-10_000, $this->huf), Money::of(-10_000, $this->huf), Money::of(0, $this->huf), Money::of(10_000, $this->huf), 1, $at),
                ];
            }

            public function forAccount(string $accountCode, string $currency): ?AccountBalance
            {
                return null;
            }

            public function refreshedAt(): ?Carbon
            {
                return $this->refreshed;
            }

            public function isProvisional(): bool
            {
                return $this->provisional;
            }
        });
    };

    $this->entry = function (string $description, int $minor): string {
        $money = Money::of($minor, $this->huf);

        return app(Ledger::class)->post(new JournalEntryDraft(
            description: $description,
            currency: $this->huf,
            lines: [JournalLineDraft::debit('1200', $money, $money), JournalLineDraft::credit('4100', $money, $money)],
        ))->id;
    };
});

it('az egyenlegek számlánként, a számlatükör nevével, FORMÁZVA jönnek', function () {
    ($this->balances)();

    $props = $this->withSession($this->session)->get('/admin/ledger')->assertOk()->viewData('page')['props'];
    $receivable = collect($props['balances'])->firstWhere('account', '1200');

    $revenue = collect($props['balances'])->firstWhere('account', '4100');

    expect($receivable)->toMatchArray([
        'account' => '1200', 'name' => 'Vevőkövetelés', 'type' => 'asset',
        'balance' => Money::of(12_700, $this->huf)->displayIn('en'), 'side' => 'debit',
        'hufBalance' => Money::of(12_700, $this->huf)->displayIn('en'), 'hufSide' => 'debit',
    ])
        ->and(array_keys($receivable))->toEqualCanonicalizing(['account', 'name', 'type', 'balance', 'side', 'hufBalance', 'hufSide', 'lineCount'])
        // THE SIDE, NOT A MINUS SIGN. Debit minus credit made every revenue,
        // liability and equity balance negative — "−12 M revenue" quoted in a
        // board meeting reads as a loss. A credit balance is a credit balance.
        ->and($revenue)->toMatchArray(['balance' => Money::of(10_000, $this->huf)->displayIn('en'), 'side' => 'credit']);
});

it('a PROVIZÓRIKUS jelzés és a frissítés ideje ott van', function (bool $provisional) {
    // Egy provizórikus főkönyv számai egy igazgatósági ülésen idézve
    // hitelesnek hangzanak — ha a képernyő nem mondja meg, mi az.
    ($this->balances)($provisional);

    $props = $this->withSession($this->session)->get('/admin/ledger')->viewData('page')['props'];

    expect($props['provisional'])->toBe($provisional)->and($props['refreshedAt'])->not->toBeNull()
        ->and($props['stale'])->toBeFalse();
})->with([true, false]);

it('ELAVULT egyenleget jelez, ha a frissítés elmaradt', function () {
    // After go-live a stopped refresh would show days-old balances as the book
    // of record, with nothing but a raw timestamp beside them. The refresh
    // runs every fifteen minutes; past twice that, the page says so.
    ($this->balances)(false, now()->subHours(2));

    expect($this->withSession($this->session)->get('/admin/ledger')->viewData('page')['props']['stale'])->toBeTrue();
});

it('a lezárt és az újranyitott hónapok látszanak', function () {
    ($this->balances)();
    // August was closed, REOPENED (by someone else, with a reason), and closed
    // again: two rows for one month. The current state must stand first, and
    // the reopening must name who reopened it — not the one who closed it.
    // Inserted already reopened: the owner connection that reopens a month
    // cannot see this test's uncommitted rows.
    DB::table('accounting_periods')->insert([
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => 2026, 'month' => 7,
            'closed_at' => '2026-08-05 10:00:00+00', 'closed_by' => 'sso-bela', 'created_at' => now(), 'updated_at' => now(),
            'reopened_at' => null, 'reopened_by' => null, 'reopen_reason' => null],
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => 2026, 'month' => 8,
            'closed_at' => '2026-09-05 10:00:00+00', 'closed_by' => 'sso-bela', 'created_at' => now(), 'updated_at' => now(),
            'reopened_at' => '2026-09-08 10:00:00+00', 'reopened_by' => 'sso-cecil', 'reopen_reason' => 'kimaradt számla'],
    ]);
    DB::table('accounting_periods')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'year' => 2026, 'month' => 8,
        'closed_at' => '2026-09-12 10:00:00+00', 'closed_by' => 'sso-bela', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $periods = $this->withSession($this->session)->get('/admin/ledger')->viewData('page')['props']['periods'];

    expect(array_column($periods, 'month'))->toBe(['2026-08', '2026-08', '2026-07'])
        // The current closing first; its predecessor carries the reopening.
        ->and($periods[0]['reopenedAt'])->toBeNull()
        ->and($periods[1])->toMatchArray(['reopenedBy' => 'sso-cecil', 'reopenReason' => 'kimaradt számla'])
        ->and(array_unique(array_column($periods, 'id')))->toHaveCount(3);
});

it('a napló a tételeket a soraikkal mutatja, az összegek FORMÁZVA', function () {
    ($this->balances)();
    ($this->entry)('Billing document finalised', 12_700);

    $props = $this->withSession($this->session)->get('/admin/ledger/journal')->assertOk()->viewData('page')['props'];
    $entry = $props['entries'][0];

    expect($entry['description'])->toBe('Billing document finalised')
        // No global sequence: the gaps between one tenant's numbers count
        // what the other tenants booked (DatabaseJournal says so itself).
        ->and($entry)->not->toHaveKey('sequence')
        ->and($entry['lines'])->toHaveCount(2)
        ->and($entry['lines'][0])->toMatchArray(['account' => '1200', 'debit' => Money::of(12_700, $this->huf)->displayIn('en'), 'credit' => null])
        ->and($props['withheld'])->toBeFalse();
});

it('a napló lapoz, átfedés nélkül — és az elrontott kurzor az elejéről kezd', function () {
    ($this->balances)();
    foreach (range(1, 3) as $i) {
        ($this->entry)("tetel {$i}", 1_000 * $i);
    }

    $first = $this->withSession($this->session)->get('/admin/ledger/journal?limit=2')->viewData('page')['props'];
    $second = $this->withSession($this->session)->get('/admin/ledger/journal?limit=2&cursor='.urlencode((string) $first['nextCursor']))->viewData('page')['props'];
    $garbage = $this->withSession($this->session)->get('/admin/ledger/journal?cursor=%FF%0Ajunk')->assertOk()->viewData('page')['props'];

    $a = array_column($first['entries'], 'id');
    $b = array_column($second['entries'], 'id');

    expect($a)->toHaveCount(2)->and($b)->toHaveCount(1)->and(array_intersect($a, $b))->toBe([])
        ->and($garbage['entries'])->toHaveCount(3)
        // And the page SAYS it started over, rather than leaving the reader to
        // believe they are where the link was taking them.
        ->and($garbage['cursorDiscarded'])->toBeTrue()
        ->and($first['cursorDiscarded'])->toBeFalse();
});

it('a readonly és a support NEM látja a ledgert — a finance igen', function () {
    ($this->balances)();

    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/ledger')->assertForbidden();
        $this->withSession(($this->sessionAs)($role))->get('/admin/ledger/journal')->assertForbidden();
    }

    $this->withSession($this->session)->get('/admin/ledger')->assertOk();
});

it('idegen bérlő tételei nem látszanak a naplóban', function () {
    ($this->balances)();
    $other = Tenant::create(['slug' => 'led-beta', 'name' => 'Béta', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($other->id, fn () => ($this->entry)('idegen', 999), Mode::Test);
    ($this->entry)('sajat', 111);

    $entries = $this->withSession($this->session)->get('/admin/ledger/journal')->viewData('page')['props']['entries'];

    expect(array_column($entries, 'description'))->toBe(['sajat']);
});

it('bérlő nélkül a választást kéri', function () {
    ($this->balances)();

    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['finance']),
    ])->get('/admin/ledger')->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()->and($props['balances'])->toBe([]);
});

it('ha a Journal VISSZATARTOTT tételt jelez, a képernyő kimondja', function () {
    // A valódi helyzet egy másik, nyitott tranzakciót kíván — azt a
    // `JournalPagingRaceTest` méri. A képernyő dolga, hogy a jelzést
    // továbbadja, ne nyelje el: egy hiányos lista, ami teljesnek látszik,
    // pont az, amit a jelző megelőz.
    app()->instance(Journal::class, new class implements Journal
    {
        public function settledBelow(): int
        {
            return 1;
        }

        public function page(?string $cursor, int $limit, ?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): JournalPage
        {
            return new JournalPage([], null);
        }

        public function trialBalance(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): array
        {
            return [];
        }

        public function withheld(?Carbon $from = null, ?Carbon $to = null, ?int $settledBelow = null): bool
        {
            return true;
        }

        public function revenueByDay(Carbon $from, Carbon $to, ?int $settledBelow = null): array
        {
            return [];
        }
    });

    expect($this->withSession($this->session)->get('/admin/ledger/journal')->viewData('page')['props']['withheld'])->toBeTrue();
});

it('ha a pillanatkép még NEM KÉSZÜLT EL, ezt mondja — nem azt, hogy nincs könyvelt tétel', function () {
    // A new tenant books entries before the fifteen-minute refresh includes
    // them. "No entries booked yet" would then be false — and if the refresh
    // stops, false indefinitely, with `stale` unable to fire for lack of a
    // timestamp to compare.
    ($this->balances)(true, null, false);

    $props = $this->withSession($this->session)->get('/admin/ledger')->viewData('page')['props'];

    expect($props['built'])->toBeFalse()->and($props['balances'])->toBe([]);
});

it('ELLENTÉTES oldalú deviza- és forintegyenleg igazan látszik', function () {
    // EUR 100 at 390 debited and 99 at 400 credited: one euro on the debit
    // side, 600 forint on the CREDIT side. Each column takes its side from its
    // own sign — measured by the reviewer, pinned here.
    $eur = new Currency('EUR', 2);
    $at = Carbon::parse('2026-09-24 03:00:00');
    ($this->balances)(true, null, true, [
        new AccountBalance('1200', Money::of(100, $eur), Money::of(-600, $this->huf), Money::of(10_000, $eur), Money::of(9_900, $eur), 2, $at),
    ]);

    $row = $this->withSession($this->session)->get('/admin/ledger')->viewData('page')['props']['balances'][0];

    expect($row['side'])->toBe('debit')->and($row['hufSide'])->toBe('credit');
});

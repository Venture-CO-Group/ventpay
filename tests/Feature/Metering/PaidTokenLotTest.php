<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\PaidWalletOverdraftRefused;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A kifizetett token-tétel és az értéke (M6.4b PR 5, HUMAN-QUEUE #52).
 *
 * A tétel nettó értéke N a vásárláskor kötelezettség (2300). Minden token, ami
 * elhagyja — fogyasztás vagy lejárat —, a tétel még álló értékéből kap részt
 * (largest remainder, [elvitt, megmaradó] arányban), és a tételt kiürítő
 * allokáció a teljes maradékot viszi: a felszabadítások összege bitre N.
 * Allokációnként egy `tokens.consumed` / `tokens.expired` ledger-esemény.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-10-21T08:00:00Z'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->customerId = app(Customers::class)->create('Vevő')->id;
    $this->tokens = app(TokenWallets::class);
    $this->wallet = $this->tokens->open($this->customerId, 'ventsign')->id;
    $this->huf = new Currency('HUF', 0);
});

afterEach(fn () => Carbon::setTestNow());

function released(string $name): array
{
    return DB::table('outbox_events')->where('name', $name)->orderBy('created_at')->get()
        ->map(fn (object $row): array => json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR))
        ->all();
}

it('a kifizetett tétel a nettó értékével kerül a tárcába, és egy bizonylat egyszer', function () {
    $document = (string) Str::uuid();

    $lot = $this->tokens->creditPaidLot($this->wallet, 100, 'token-order:x', null, Money::of(50_000, $this->huf), $document);
    $again = $this->tokens->creditPaidLot($this->wallet, 100, 'token-order:x', null, Money::of(50_000, $this->huf), $document);

    expect($again->id)->toBe($lot->id)
        ->and($this->tokens->balance($this->wallet))->toBe(100)
        ->and((int) DB::table('token_transactions')->where('id', $lot->id)->value('value_minor'))->toBe(50_000);
});

it('a 24-es aranyminta szabálya: 7 token 50 000-ért — 21 429, 14 286, a lejárat 14 285', function () {
    $this->tokens->creditPaidLot($this->wallet, 7, 'token-order:y', Carbon::parse('2026-12-01'), Money::of(50_000, $this->huf), (string) Str::uuid());

    $this->tokens->consume($this->wallet, 3, 'env-1');
    $this->tokens->consume($this->wallet, 2, 'env-2');
    $this->tokens->expire(Carbon::parse('2026-12-02'));

    $consumed = array_column(released('tokens.consumed'), 'amount_minor');
    $expired = array_column(released('tokens.expired'), 'amount_minor');

    expect($consumed)->toBe([21_429, 14_286])
        ->and($expired)->toBe([14_285])
        ->and(array_sum($consumed) + array_sum($expired))->toBe(50_000);

    $event = released('tokens.consumed')[0];
    expect($event['currency'])->toBe('HUF')
        ->and($event['wallet_id'])->toBe($this->wallet)
        ->and($event['tokens'])->toBe(3);
});

it('az overdraftot a következő kifizetett tétel rendezi, és AKKOR szabadul fel az érték', function () {
    $this->tokens->allowOverdraft($this->wallet, 10);
    $this->tokens->consume($this->wallet, 4, 'env-overdraft');

    // Tétel nélkül nincs mit felszabadítani.
    expect(released('tokens.consumed'))->toBe([]);

    $this->tokens->creditPaidLot($this->wallet, 10, 'token-order:z', null, Money::of(10_000, $this->huf), (string) Str::uuid());

    expect(array_column(released('tokens.consumed'), 'amount_minor'))->toBe([4_000]);
});

it('az árazatlan (adminisztrátori) tétel nem szabadít fel semmit — nem volt mögötte pénz', function () {
    $this->tokens->purchase($this->wallet, 10, 'admin-grant');
    $this->tokens->consume($this->wallet, 3, 'env-free');

    expect(released('tokens.consumed'))->toBe([])
        ->and(DB::table('token_allocations')->whereNotNull('value_minor')->count())->toBe(0);
});

it('a felszabadítás determinisztikus azonosítóval megy ki: allokációnként egy esemény', function () {
    $this->tokens->creditPaidLot($this->wallet, 5, 'token-order:w', null, Money::of(5_000, $this->huf), (string) Str::uuid());
    $this->tokens->consume($this->wallet, 2, 'env-a');
    // Ugyanaz a kulcs újra: nincs új mozgás, nincs új esemény.
    $this->tokens->consume($this->wallet, 2, 'env-a');

    expect(released('tokens.consumed'))->toHaveCount(1);
});

it('TULAJDONSÁG: bármilyen fogyasztási és lejárati sorrendre a kiürült tétel pontosan N-t szabadít fel', function () {
    mt_srand(20261021);

    for ($round = 0; $round < 40; $round++) {
        $wallet = $this->tokens->open($this->customerId, 'prop-'.$round)->id;
        $tokens = mt_rand(1, 60);
        $value = mt_rand(0, 250_000);
        $lot = $this->tokens->creditPaidLot($wallet, $tokens, 'prop-'.$round, Carbon::parse('2026-12-01'), Money::of($value, $this->huf), (string) Str::uuid());

        $left = $tokens;
        $step = 0;

        while ($left > 0 && mt_rand(0, 4) > 0) {
            $take = mt_rand(1, $left);
            $this->tokens->consume($wallet, $take, "prop-{$round}-".$step++);
            $left -= $take;
        }

        $this->tokens->expire(Carbon::parse('2026-12-02'));

        $allocations = DB::table('token_allocations')->where('lot_id', $lot->id)->get(['amount', 'value_minor']);

        expect((int) $allocations->sum('amount'))->toBe($tokens, "round {$round}: tokens")
            ->and((int) $allocations->sum('value_minor'))->toBe($value, "round {$round}: value")
            ->and($allocations->every(fn (object $a): bool => (int) $a->value_minor >= 0))->toBeTrue();

        Carbon::setTestNow(Carbon::parse('2026-10-21T08:00:00Z'));
    }
});

it('az adatbázis az értéket csak kifizetett vásárláson, és nem negatív felszabadítást fogad', function () {
    $refused = function (Closure $write): void {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514');

            return;
        }

        test()->fail('Az adatbázis elfogadta.');
    };

    $refused(fn () => DB::table('token_transactions')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'wallet_id' => $this->wallet,
        'amount' => -1, 'kind' => 'consumption', 'consumption_key' => 'x', 'value_minor' => 5, 'value_currency' => 'HUF',
        'billing_document_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
    ]));
});

it('TULAJDONSÁG: több fizetett tétel, árazatlan tétel és overdraft keverékén is tételenként pontosan N', function () {
    mt_srand(20261028);

    for ($round = 0; $round < 25; $round++) {
        $wallet = $this->tokens->open($this->customerId, 'mix-'.$round)->id;
        $this->tokens->allowOverdraft($wallet, 20);
        $limit = 20;
        $lots = [];
        $balance = 0;

        for ($step = 0; $step < 30; $step++) {
            $roll = mt_rand(1, 10);

            if ($roll <= 3) {
                $tokens = mt_rand(1, 25);
                $value = mt_rand(0, 90_000);
                $lot = $this->tokens->creditPaidLot($wallet, $tokens, "mix-{$round}-{$step}", Carbon::parse('2026-12-01'), Money::of($value, $this->huf), (string) Str::uuid());
                $lots[$lot->id] = [$tokens, $value];
                $balance += $tokens;
                // #82 (a): a paid lot closes the overdraft down to what is still owed.
                $limit = min($limit, max(0, -$balance));
            } elseif ($roll === 4) {
                // Árazatlan jóváírás: semmit nem szabadíthat fel.
                $tokens = mt_rand(1, 10);
                $this->tokens->purchase($wallet, $tokens, "grant-{$round}-{$step}", Carbon::parse('2026-12-01'));
                $balance += $tokens;
            } elseif ($balance + $limit > 0) {
                $take = mt_rand(1, max(1, min(15, $balance + $limit)));
                $this->tokens->consume($wallet, $take, "mix-{$round}-c{$step}");
                $balance -= $take;
            }
        }

        // A végén egy nagy tétel rendezi az overdraftot, és minden lejár.
        $closing = $this->tokens->creditPaidLot($wallet, 40, "mix-{$round}-close", Carbon::parse('2026-12-01'), Money::of(40_000, $this->huf), (string) Str::uuid());
        $lots[$closing->id] = [40, 40_000];
        $this->tokens->expire(Carbon::parse('2026-12-02'));

        foreach ($lots as $lotId => [$tokens, $value]) {
            $allocations = DB::table('token_allocations')->where('lot_id', $lotId)->get(['amount', 'value_minor']);

            expect((int) $allocations->sum('amount'))->toBe($tokens, "round {$round}: lot tokens")
                ->and((int) $allocations->sum('value_minor'))->toBe($value, "round {$round}: lot value");
        }

        // Árazatlan tételből soha nem szabadul fel érték.
        expect(DB::table('token_allocations')
            ->join('token_transactions', 'token_transactions.id', '=', 'token_allocations.lot_id')
            ->whereNull('token_transactions.value_minor')
            ->whereNotNull('token_allocations.value_minor')
            ->where('token_transactions.wallet_id', $wallet)
            ->count())->toBe(0);
    }
});

it('nem árult devizájú értékkel nem ír jóvá kifizetett tételt', function () {
    expect(fn () => $this->tokens->creditPaidLot($this->wallet, 10, 'usd', null, Money::of(1_000, new Currency('USD', 2)), (string) Str::uuid()))
        ->toThrow(InvalidArgumentException::class, 'USD');
});

it('eurós tétel: a felszabadítás euróban megy ki, centre pontosan, a bizonylatával', function () {
    $document = (string) Str::uuid();
    $this->tokens->creditPaidLot($this->wallet, 3, 'eur', null, Money::of(1_000, new Currency('EUR', 2)), $document);

    $this->tokens->consume($this->wallet, 1, 'eur-1');
    $this->tokens->consume($this->wallet, 1, 'eur-2');
    $this->tokens->consume($this->wallet, 1, 'eur-3');

    $released = DB::table('outbox_events')->where('name', 'tokens.consumed')->get()
        ->map(fn (object $row): array => json_decode((string) $row->payload, true));

    expect($released->pluck('currency')->unique()->all())->toBe(['EUR'])
        ->and($released->pluck('billing_document_id')->unique()->all())->toBe([$document])
        ->and((int) $released->sum('amount_minor'))->toBe(1_000);
});

it('ugyanaz a bizonylat más értékkel hiba, nem a régi tétel csendes visszaadása', function () {
    $document = (string) Str::uuid();
    $this->tokens->creditPaidLot($this->wallet, 10, 'x', null, Money::of(10_000, $this->huf), $document);

    expect(fn () => $this->tokens->creditPaidLot($this->wallet, 10, 'x', null, Money::of(9_999, $this->huf), $document))
        ->toThrow(InvalidArgumentException::class);
});

it('az adatbázis a negatív felszabadítást és a bizonylat nélküli értéket is megtagadja', function () {
    $refused = function (Closure $write): void {
        try {
            DB::transaction($write);
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514');

            return;
        }

        test()->fail('Az adatbázis elfogadta.');
    };

    $lot = $this->tokens->creditPaidLot($this->wallet, 10, 'y', null, Money::of(10_000, $this->huf), (string) Str::uuid());
    $draw = $this->tokens->consume($this->wallet, 1, 'env-neg');

    $refused(fn () => DB::table('token_allocations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'transaction_id' => $draw->id,
        'lot_id' => $lot->id, 'amount' => 1, 'value_minor' => -1, 'created_at' => now(), 'updated_at' => now(),
    ]));

    $refused(fn () => DB::table('token_transactions')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'wallet_id' => $this->wallet,
        'amount' => 5, 'kind' => 'purchase', 'value_minor' => 5_000, 'value_currency' => 'HUF',
        'created_at' => now(), 'updated_at' => now(),
    ]));
});

it('#82 (a): fizetett tételes tárcán nincs overdraft — nem nulla limit elutasítva, a nulla mindig mehet', function () {
    $this->tokens->creditPaidLot($this->wallet, 10, 'token-order:paid', null, Money::of(10_000, $this->huf), (string) Str::uuid());

    expect(fn () => $this->tokens->allowOverdraft($this->wallet, 5))
        ->toThrow(PaidWalletOverdraftRefused::class);

    $this->tokens->allowOverdraft($this->wallet, 0);

    expect((int) DB::table('token_wallets')->where('id', $this->wallet)->value('overdraft_limit'))->toBe(0);
});

it('#82 (a), a másik irány: a korábban adott overdraftot az első fizetett tétel a még tartozott mélységre zárja', function () {
    $wallet = $this->tokens->open($this->customerId, 'od-close')->id;
    $this->tokens->allowOverdraft($wallet, 10);
    $this->tokens->consume($wallet, 8, 'od-1');

    $this->tokens->creditPaidLot($wallet, 5, 'od-paid', null, Money::of(5_000, $this->huf), (string) Str::uuid());

    // −8 + 5 = −3: a 3 még tartozott marad rendezhető, új overdraft nincs.
    expect((int) DB::table('token_wallets')->where('id', $wallet)->value('overdraft_limit'))->toBe(3);

    $this->tokens->creditPaidLot($wallet, 5, 'od-paid-2', null, Money::of(5_000, $this->huf), (string) Str::uuid());
    expect((int) DB::table('token_wallets')->where('id', $wallet)->value('overdraft_limit'))->toBe(0);
});

it('sok apró fogyasztás: az érték a tokenekkel arányosan szabadul fel, nem marad bent (M6.17)', function () {
    // 1 token = 0,02 forint: húszasával (0,4) lépésenként kerekítve a 40%-os
    // felhasználás 5 forintot szabadítana fel a 8 helyett.
    $this->tokens->creditPaidLot($this->wallet, 1_000, 'token-order:ai', null, Money::of(20, $this->huf), $document = (string) Str::uuid());

    foreach (range(1, 20) as $i) {
        $this->tokens->consume($this->wallet, 20, 'gen-'.$i);
    }

    expect(array_sum(array_column(released('tokens.consumed'), 'amount_minor')))->toBe(8)
        ->and($this->tokens->revokeUnspent($document, 'credit:x')->value->amountMinor)->toBe(12);
});

it('TULAJDONSÁG: bármennyi lépés után a felszabadult érték az arányos rész, egy egységen belül', function () {
    mt_srand(20270101);

    for ($round = 0; $round < 10; $round++) {
        $wallet = $this->tokens->open($this->customerId, 'cum-'.$round)->id;
        $tokens = mt_rand(20, 5_000);
        $value = mt_rand(0, 3_000);
        $lot = $this->tokens->creditPaidLot($wallet, $tokens, 'cum-'.$round, null, Money::of($value, $this->huf), (string) Str::uuid());
        $taken = 0;

        for ($step = 0; $step < 12 && $taken < $tokens; $step++) {
            $take = min(mt_rand(1, 5), $tokens - $taken);
            $this->tokens->consume($wallet, $take, "cum-{$round}-{$step}");
            $taken += $take;

            $released = (int) DB::table('token_allocations')->where('lot_id', $lot->id)->sum('value_minor');
            // |felszabadult × darab − érték × elvitt| < darab, egészekkel.
            expect(abs($released * $tokens - $value * $taken))->toBeLessThan($tokens);
        }
    }
});

it('a régi szabállyal lemaradt tétel a következő fogyasztáskor pótol, és a végén pontosan az árát adja', function () {
    $lot = $this->tokens->creditPaidLot($this->wallet, 1_000, 'token-order:behind', null, Money::of(1_000, $this->huf), (string) Str::uuid());
    $common = ['tenant_id' => $this->tenant->id, 'created_at' => now(), 'updated_at' => now()];
    DB::table('token_transactions')->insert($common + ['id' => $old = (string) Str::uuid(), 'wallet_id' => $this->wallet, 'amount' => -500, 'kind' => 'consumption', 'consumption_key' => 'old-1']);
    DB::table('token_allocations')->insert($common + ['id' => (string) Str::uuid(), 'transaction_id' => $old, 'lot_id' => $lot->id, 'amount' => 500, 'value_minor' => 0]);
    DB::table('token_wallets')->where('id', $this->wallet)->update(['balance' => 500]);

    $this->tokens->consume($this->wallet, 1, 'new-1');
    expect(array_column(released('tokens.consumed'), 'amount_minor'))->toBe([501]);

    $this->tokens->consume($this->wallet, 499, 'new-2');
    expect((int) DB::table('token_allocations')->where('lot_id', $lot->id)->sum('value_minor'))->toBe(1_000);
});

it('a régi szabállyal túl sokat felszabadított tétel nem ad vissza pénzt: megvárja, míg a tokenek utolérik', function () {
    $lot = $this->tokens->creditPaidLot($this->wallet, 10, 'token-order:old', null, Money::of(6, $this->huf), (string) Str::uuid());
    // Ahogy a régi szabály hagyta: egy elvitt token, 3 forinttal. (A tábla
    // csak beszúrható, ezért a sor eleve így születik.)
    $now = now();
    $common = ['tenant_id' => $this->tenant->id, 'created_at' => $now, 'updated_at' => $now];
    DB::table('token_transactions')->insert($common + ['id' => $old = (string) Str::uuid(), 'wallet_id' => $this->wallet, 'amount' => -1, 'kind' => 'consumption', 'consumption_key' => 'old-1']);
    DB::table('token_allocations')->insert($common + ['id' => (string) Str::uuid(), 'transaction_id' => $old, 'lot_id' => $lot->id, 'amount' => 1, 'value_minor' => 3]);
    DB::table('token_wallets')->where('id', $this->wallet)->update(['balance' => 9]);

    $this->tokens->consume($this->wallet, 1, 'new-1');
    $this->tokens->consume($this->wallet, 8, 'new-2');

    expect(DB::table('token_allocations')->where('lot_id', $lot->id)->pluck('value_minor')->map(fn ($v) => (int) $v)->sort()->values()->all())->toBe([0, 3, 3]);
});

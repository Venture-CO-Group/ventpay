<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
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
    $this->context->bind($this->tenant->id);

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

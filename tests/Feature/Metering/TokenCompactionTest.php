<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\ConsumptionKeyReused;
use App\Modules\Metering\Domain\Contracts\TokenBrowse;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Metering\Infrastructure\DatabaseTokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * M6.6d — a token-mozgások tömörítése (HUMAN-QUEUE #54). Csak ami nullára
 * jön ki: kimerült tételek és a pontosan belőlük húzó levonások. Az egyenleg
 * bitre változatlan, és egy tömörített kulcs újrapróbálása nem von le újra.
 */
beforeEach(function () {
    config()->set('ventpay.retention.token_compaction_enabled', true);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->tokens = app(TokenWallets::class);
    $this->wallet = $this->tokens->open(app(Customers::class)->create('Token Ügyfél')->id, 'ventsign')->id;
});

afterEach(fn () => Carbon::setTestNow());

/** Visszadátumozza a tárca eddigi mozgásait — így lesznek „régiek". */
function age_movements(string $walletId, int $days): void
{
    DB::connection('pgsql_owner')->statement("select set_config('ventpay.tenant_id', ?, false)", [test()->tenant->id]);
    DB::connection('pgsql_owner')->table('token_transactions')->where('wallet_id', $walletId)
        ->update(['created_at' => now()->subDays($days)]);
}

function movements_of(string $walletId): int
{
    return DB::table('token_transactions')->where('wallet_id', $walletId)->count();
}

it('a kimerült régi tételt és a belőle húzó levonásokat összevonja, az egyenleg nem mozdul', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 6, 'boritek-1');
    $this->tokens->consume($this->wallet, 4, 'boritek-2');
    age_movements($this->wallet, 500);
    $this->tokens->purchase($this->wallet, 5, 'csomag-2');

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect($this->tokens->balance($this->wallet))->toBe(5)
        ->and((int) DB::table('token_transactions')->where('wallet_id', $this->wallet)->sum('amount'))->toBe(5)
        ->and(DB::table('token_transactions')->where('wallet_id', $this->wallet)->where('kind', 'opening')->count())->toBe(1)
        ->and(DB::table('token_transactions')->where('wallet_id', $this->wallet)->where('reference', 'csomag-1')->exists())->toBeFalse()
        ->and(DB::table('token_transactions')->where('wallet_id', $this->wallet)->whereNotNull('consumption_key')->count())->toBe(0);
});

it('egy tömörített kulcs újrapróbálása nem von le másodszor', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 10, 'boritek-1');
    age_movements($this->wallet, 500);
    $this->tokens->purchase($this->wallet, 10, 'csomag-2');

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect(fn () => $this->tokens->consume($this->wallet, 10, 'boritek-1'))->toThrow(ConsumptionKeyReused::class)
        ->and($this->tokens->balance($this->wallet))->toBe(10);
});

it('részben elhasznált régi tételhez nem nyúl', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 6, 'boritek-1');
    age_movements($this->wallet, 500);

    $before = movements_of($this->wallet);
    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect(movements_of($this->wallet))->toBe($before)
        ->and($this->tokens->balance($this->wallet))->toBe(4);
});

it('a régi és új tételből egyszerre húzó levonást és a régi tételt is meghagyja', function () {
    $this->tokens->purchase($this->wallet, 5, 'csomag-1');
    age_movements($this->wallet, 500);
    $this->tokens->purchase($this->wallet, 5, 'csomag-2');
    $this->tokens->consume($this->wallet, 8, 'boritek-1');
    // A levonás maga is régi legyen: a régi tétel minden húzója régi, de
    // az egyik húzó egy friss tételből is húzott.
    DB::connection('pgsql_owner')->statement("select set_config('ventpay.tenant_id', ?, false)", [$this->tenant->id]);
    DB::connection('pgsql_owner')->table('token_transactions')->where('consumption_key', 'boritek-1')->update(['created_at' => now()->subDays(500)]);

    $before = movements_of($this->wallet);
    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect(movements_of($this->wallet))->toBe($before)
        ->and($this->tokens->balance($this->wallet))->toBe(2);
});

it('másodszor futtatva nem von össze semmit', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 10, 'boritek-1');
    age_movements($this->wallet, 500);

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();
    $this->artisan('ventpay:compact-tokens')->assertSuccessful()->expectsOutputToContain('0 token movement(s) folded');
});

it('véletlen történetekre is: a nyitott tételek maradéka, az egyenleg és a mozgások összege nem változik', function (int $seed) {
    mt_srand($seed);

    // Egy biztosan kimerülő pár az elején: a FIFO az első levonást ebből
    // az egy tételből húzza, tehát a zárt halmaz nem üres.
    $this->tokens->purchase($this->wallet, 3, 'csomag-elso');
    $this->tokens->consume($this->wallet, 3, 'boritek-elso');

    foreach (range(1, 40) as $i) {
        $balance = $this->tokens->balance($this->wallet);

        if ($balance < 5 || mt_rand(0, 2) === 0) {
            $this->tokens->purchase($this->wallet, mt_rand(1, 20), 'csomag-'.$i);
        } else {
            $this->tokens->consume($this->wallet, mt_rand(1, min(8, $balance)), 'boritek-'.$i);
        }

        if ($i === 25) {
            age_movements($this->wallet, 500);
        }
    }

    $browse = app(TokenBrowse::class);
    $lotsBefore = json_encode($browse->openLots($this->wallet));
    $before = $this->tokens->balance($this->wallet);
    $movementsBefore = movements_of($this->wallet);

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect(json_encode($browse->openLots($this->wallet)))->toBe($lotsBefore)
        ->and((int) DB::table('token_transactions')->where('wallet_id', $this->wallet)->sum('amount'))->toBe($before)
        // Valóban összevont valamit: a mozgások száma csökkent (a nyitó sor
        // eggyel növeli, tehát legalább két sornak kellett eltűnnie).
        ->and(movements_of($this->wallet))->toBeLessThan($movementsBefore);

    if ($before > 0) {
        $this->tokens->consume($this->wallet, 1, 'utana');
        expect($this->tokens->balance($this->wallet))->toBe($before - 1);
    }
})->with([20260927, 1, 7, 42, 1234, 99991]);

it('tömörítés után a tárca mozgáslistája megnyílik, a nyitó sorral együtt', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 10, 'boritek-1');
    age_movements($this->wallet, 500);

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    $page = app(TokenBrowse::class)->transactions($this->wallet);

    expect(collect($page->transactions)->map(fn ($item) => $item->kind->value)->all())->toContain('opening');
});

it('kikapcsolva semmihez nem nyúl', function () {
    config()->set('ventpay.retention.token_compaction_enabled', false);
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 10, 'boritek-1');
    age_movements($this->wallet, 500);

    $before = movements_of($this->wallet);
    $this->artisan('ventpay:compact-tokens')->assertSuccessful()->expectsOutputToContain('is off');

    expect(movements_of($this->wallet))->toBe($before);
});

it('a tombstone kulcsforgatás után is fog: a régi kulcs alatt írt digest megtalálható', function () {
    $this->tokens->purchase($this->wallet, 10, 'csomag-1');
    $this->tokens->consume($this->wallet, 10, 'boritek-1');
    age_movements($this->wallet, 500);
    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    $keys = config('ventpay.metering.reference_keys');
    $old = config('ventpay.metering.reference_key_id');
    config()->set('ventpay.metering.reference_keys', $keys + ['v9' => str_repeat('z', 64)]);
    config()->set('ventpay.metering.reference_key_id', 'v9');

    $this->tokens->purchase($this->wallet, 10, 'csomag-2');

    expect(fn () => $this->tokens->consume($this->wallet, 10, 'boritek-1'))->toThrow(ConsumptionKeyReused::class);

    config()->set('ventpay.metering.reference_key_id', $old);
});

it('a tombstone digestje rögzített vektort ad — a hatókör vagy a hívás alakja nem mozdulhat (KAT)', function () {
    // Egy átírt hatókör-konstans vagy egy megváltozott hívás minden meglévő
    // tombstone-t megtalálhatatlanná tenne: egy tömörített kulcs újra levonna.
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-kat-tombstone-secret-0001-abcdef']);

    expect((new ReferenceDigest)->of(
        '01a0e0af-0000-7000-8000-000000000001',
        DatabaseTokenWallets::COMPACTED_KEY_SCOPE,
        'ventsign:envelope_9f3a',
    ))->toBe('00b443e586ff177ef44eb4982d89a4baecf7874ee9c770b5ee1f81416aa2476a');
});

it('egy évnél rövidebb részletességet nem fogad el', function () {
    config()->set('ventpay.retention.token_detail_days', 30);

    $this->artisan('ventpay:compact-tokens')->assertFailed();
});

it('a KIFIZETETT tételt nem vonja össze: a jóváírás őre és a bizonylat nyoma marad', function () {
    // M6.4b: a tétel sora hordozza a bizonylatot (egyedi), ami egy
    // visszajátszott fizetést egyszer ír jóvá — és a számlától a
    // felszabadított bevételig vezető nyomot.
    $document = (string) Str::uuid();
    $huf = new Currency('HUF', 0);
    $this->tokens->creditPaidLot($this->wallet, 10, 'token-order:x', null, Money::of(10_000, $huf), $document);
    $this->tokens->consume($this->wallet, 10, 'boritek-paid');
    age_movements($this->wallet, 500);

    $this->artisan('ventpay:compact-tokens')->assertSuccessful();

    expect(DB::table('token_transactions')->where('billing_document_id', $document)->exists())->toBeTrue()
        ->and($this->tokens->creditedFor($document))->toBeTrue();

    // És egy visszajátszás nem ír jóvá másodszor.
    $this->tokens->creditPaidLot($this->wallet, 10, 'token-order:x', null, Money::of(10_000, $huf), $document);
    expect($this->tokens->balance($this->wallet))->toBe(0);
});

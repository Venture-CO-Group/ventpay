<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use App\Modules\Platform\Infrastructure\Money\MoneyCast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A probe table, because the first model with money on it arrives with M1's
 * catalogue. The cast is what this packet delivers, and it needs a column pair
 * to be measured against.
 */
beforeEach(function () {
    // Dropped here rather than in afterEach: at that point the test's own
    // transaction is still open and holds a lock on the table, so the DROP
    // would wait for a rollback that has not happened yet.
    Schema::connection('pgsql_owner')->dropIfExists('money_probes');

    Schema::connection('pgsql_owner')->create('money_probes', function ($table): void {
        $table->uuid('id')->primary();
        $table->bigInteger('amount_minor')->nullable();
        $table->char('currency', 3)->nullable();
    });

    DB::connection('pgsql_owner')->statement(
        'grant select, insert, update, delete on money_probes to '.config('ventpay.tenancy.app_role')
    );
});

function money_probe(): Model
{
    return new class extends Model
    {
        public $table = 'money_probes';

        public $timestamps = false;

        protected $keyType = 'string';

        public $incrementing = false;

        protected $fillable = ['id', 'amount', 'amount_minor', 'currency'];

        /** @return array<string, string> */
        protected function casts(): array
        {
            return ['amount' => MoneyCast::class];
        }
    };
}

it('oda-vissza veszteség nélkül fordul a DB-be', function (int $minor, string $code, int $exponent) {
    $money = Money::of($minor, new Currency($code, $exponent));

    $probe = money_probe();
    $probe->fill(['id' => (string) Str::uuid(), 'amount' => $money])->save();

    $fresh = money_probe()->newQuery()->findOrFail($probe->getKey());

    expect($fresh->amount)->toBeInstanceOf(Money::class)
        ->and($fresh->amount->amountMinor)->toBe($minor)
        ->and($fresh->amount->currency->code)->toBe($code)
        ->and($fresh->amount->currency->exponent)->toBe($exponent);
})->with([
    'eur' => [12_700, 'EUR', 2],
    'huf' => [1_000_000, 'HUF', 0],
    'negative' => [-42, 'EUR', 2],
    'zero' => [0, 'HUF', 0],
    'large' => [9_223_372_036_854_775_000, 'HUF', 0],
]);

it('két oszlopba ír: egész minor unit és kód', function () {
    $probe = money_probe();
    $probe->fill([
        'id' => (string) Str::uuid(),
        'amount' => Money::of(12_700, new Currency('EUR', 2)),
    ])->save();

    /** @var object{amount_minor: int|string, currency: string} $row */
    $row = DB::selectOne('select amount_minor, currency from money_probes where id = ?', [$probe->getKey()]);

    expect((int) $row->amount_minor)->toBe(12_700)
        ->and($row->currency)->toBe('EUR');
});

it('a kitevőt a devizatáblából olvassa vissza, nem a sorból', function () {
    // A sorban csak a kód van; a kitevő a currencies táblából jön, tehát egy
    // 100-szoros hiba nem tud átcsúszni forintnál.
    $probe = money_probe();
    $probe->fill(['id' => (string) Str::uuid(), 'amount' => Money::of(1_000, new Currency('HUF', 0))])->save();

    expect(money_probe()->newQuery()->findOrFail($probe->getKey())->amount->formatted())->toBe('1000 HUF');
});

it('a null összeg null marad', function () {
    $probe = money_probe();
    $probe->fill(['id' => (string) Str::uuid(), 'amount' => null])->save();

    expect(money_probe()->newQuery()->findOrFail($probe->getKey())->amount)->toBeNull();
});

it('floatot nem fogad el értékként', function () {
    $probe = money_probe();

    expect(fn () => $probe->fill(['id' => (string) Str::uuid(), 'amount' => 127.0])->save())
        ->toThrow(InvalidArgumentException::class);
});

it('tizedes stringet nem fogad el értékként', function () {
    $probe = money_probe();

    expect(fn () => $probe->fill(['id' => (string) Str::uuid(), 'amount' => '127.00'])->save())
        ->toThrow(InvalidArgumentException::class);
});

it('a félig kitöltött sor hangos hiba, nem néma null', function () {
    // Nyers SQL vagy adatmigráció elő tudja állítani a (12700, NULL) sort. Ha
    // ez null-ként olvasódik vissza, 12 700 minor unit csendben eltűnik.
    $id = (string) Str::uuid();

    DB::connection('pgsql_owner')->insert(
        'insert into money_probes (id, amount_minor, currency) values (?, ?, null)',
        [$id, 12_700]
    );

    expect(fn () => money_probe()->newQuery()->findOrFail($id)->amount)
        ->toThrow(InvalidArgumentException::class, 'half populated');
});

it('a deviza nélküli összeg sem tűnik el fordítva', function () {
    $id = (string) Str::uuid();

    DB::connection('pgsql_owner')->insert(
        'insert into money_probes (id, amount_minor, currency) values (?, null, ?)',
        [$id, 'EUR']
    );

    expect(fn () => money_probe()->newQuery()->findOrFail($id)->amount)
        ->toThrow(InvalidArgumentException::class);
});

it('ismeretlen devizakódra hangos hiba, nem tippelt kitevő', function () {
    $id = (string) Str::uuid();

    DB::connection('pgsql_owner')->insert(
        'insert into money_probes (id, amount_minor, currency) values (?, ?, ?)',
        [$id, 12_700, 'XYZ']
    );

    expect(fn () => money_probe()->newQuery()->findOrFail($id)->amount)
        ->toThrow(UnknownCurrency::class);
});

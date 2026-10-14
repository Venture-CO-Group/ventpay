<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 16.2: a lejárt token FIFO szerint évül el, és a ledgerben
 * `2300 → 4200` mozgással bevétellé válik.
 *
 * A lejárat az a pont, ahol a vevő pénze a miénk lesz anélkül, hogy bármit
 * adtunk volna érte. Ezért nem elég „valamennyit" leírni: azt kell leírni,
 * ami tényleg lejárt, és csak azt.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;
    $this->wallets = app(TokenWallets::class);
    $this->wallet = $this->wallets->open($this->customer, 'ventsign')->id;
});

afterEach(fn () => Carbon::setTestNow());

it('a lejárt tételből a MARADÉK évül el, a felhasznált rész nem', function () {
    // A tételből nyolcat elköltöttek: abból már bevétel lett a fogyasztáskor.
    // Újra leírva kétszer számolnánk el ugyanazt.
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->consume($this->wallet, 8, 'ventsign:envelope_a');

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and((int) DB::table('token_transactions')->where('kind', 'expiry')->value('amount'))->toBe(-2);
});

it('a LE NEM JÁRT tételhez nem nyúl', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-06-01T00:00:00Z'));

    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(10)
        ->and(DB::table('token_transactions')->where('kind', 'expiry')->count())->toBe(0);
});

it('a lejárat NÉLKÜLI tétel nem évül el soha', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:orok');

    Carbon::setTestNow(Carbon::parse('2030-01-01T10:00:00+01:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(10);
});

it('FIFO: a régebbi tételt a fogyasztás már elvitte, tehát nincs mit lejáratni', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:regi', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 10, 'pkg:uj', Carbon::parse('2026-08-01T00:00:00Z'));

    // Tíz fogyasztás: a FIFO szerint a régi tétel teljesen elfogy.
    $this->wallets->consume($this->wallet, 10, 'ventsign:envelope_a');

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    // A régiből nem maradt semmi, az újnak nincs itt az ideje.
    expect($this->wallets->balance($this->wallet))->toBe(10)
        ->and(DB::table('token_transactions')->where('kind', 'expiry')->count())->toBe(0);
});

it('a lejárat ESEMÉNYT ad, amit a ledger bevétellé könyvel', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    $event = DB::table('outbox_events')->where('name', 'token_wallet.expired')->first();

    expect($event)->not->toBeNull();

    $payload = json_decode((string) $event->payload, true);

    expect($payload['tokens'])->toBe(10)
        ->and($payload['wallet_id'])->toBe($this->wallet);
});

it('KÉTSZER futtatva nem ír le kétszer', function () {
    // Az ütemezett futás megismételhető: egy már lejáratott tételt másodszorra
    // is leírva a vevő egyenlege a semmibe menne.
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and(DB::table('token_transactions')->where('kind', 'expiry')->count())->toBe(1);
});

it('a parancs bérlőnként szűrhető', function () {
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    // Csak a MÁSIK bérlőre futtatva ez a tárca érintetlen marad.
    $this->artisan('ventpay:expire-tokens', ['--tenant' => $beta->id])->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(10);

    $this->artisan('ventpay:expire-tokens', ['--tenant' => $this->tenant->id])->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(0);
});

it('EGY bérlő hibája nem állítja meg a többit', function () {
    // A lejáratás a platform egészén fut: egy bérlő váratlan állapota nem
    // hagyhatja a többinél a mérlegben azt a kötelezettséget, ami már véget ért.
    //
    // A teszt korábbi alakja EGY bérlővel dolgozott és a teljes `TokenWallets`
    // mockolva volt: csak annyit bizonyított, hogy a parancs nem-nulla kóddal
    // lép ki. Azt, hogy a TÖBBI bérlő lefut — vagyis a nevében álló
    // állítást — nem ellenőrizte.
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    $this->wallets->purchase($this->wallet, 10, 'pkg:alpha', Carbon::parse('2026-05-10T00:00:00Z'));

    $betaWallet = app(TenantContext::class)->runFor($beta->id, function (): string {
        $customer = app(Customers::class)->create('Beta Kft.')->id;
        $wallet = $this->wallets->open($customer, 'ventsign')->id;
        $this->wallets->purchase($wallet, 20, 'pkg:beta', Carbon::parse('2026-05-10T00:00:00Z'));

        return $wallet;
    }, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    // Az ALPHA bérlő lejáratása elszáll. A bérlők sorrendje nem garantált,
    // ezért a hiba a bérlőhöz kötött, nem a hívás sorszámához.
    $real = $this->wallets;
    $wallets = Mockery::mock(TokenWallets::class);
    $wallets->shouldReceive('expire')->andReturnUsing(
        function (Carbon $asOf) use ($real): int {
            if (app(TenantContext::class)->id() === $this->tenant->id) {
                throw new RuntimeException('váratlan hiba');
            }

            return $real->expire($asOf);
        }
    );

    app()->instance(TokenWallets::class, $wallets);

    $this->artisan('ventpay:expire-tokens')->assertFailed();

    // A hiba jelezve — és a MÁSIK bérlő tokenjei mégis lejártak.
    app(TenantContext::class)->runFor($beta->id, function () use ($betaWallet, $real): void {
        expect($real->balance($betaWallet))->toBe(0);
    }, Mode::Test);

    expect($real->balance($this->wallet))->toBe(10);
});

it('a lejárat napja INKLUZÍV — az aznapi tétel lejár', function () {
    // A tesztek eddig egy nappal később futottak, ahol a `<=` és a `<`
    // ugyanazt adja. A vevőnek az „eddig érvényes" dátum az utolsó nap, és a
    // pillanat, amit tárolunk, annak a vége.
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T23:59:59Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-10T23:59:59Z'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect($this->wallets->balance($this->wallet))->toBe(0);
});

it('a KIÜRÜLT tételre nem ír nulla allokációt', function () {
    // Egy kimerült tétel a nyitott lotok közt maradva nulla összegű
    // allokációt kapna, amit a séma kényszere kivág — a fogyasztás pedig
    // elhasalna egy teljesen hétköznapi helyzetben.
    $this->wallets->purchase($this->wallet, 5, 'pkg:elso');
    $this->wallets->purchase($this->wallet, 5, 'pkg:masodik');

    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a');
    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_b');

    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and(DB::table('token_allocations')->where('amount', 0)->count())->toBe(0);
});

it('AZONOS lejáratú tételek sorrendje a beszúrásé', function () {
    // Fagyasztott órán két tétel `expires_at`-je és `created_at`-je is azonos:
    // a sorrendet a monoton sorszám dönti, nem a véletlen azonosító.
    // Három tétel, nem kettő: kettővel a sorrend nélküli rendezés is 50%-ban
    // zöld lenne — a Postgres sorrendje határozatlan —, tehát a teszt minden
    // második futáson igazolna egy hibás kódot. Hárommal ez 1/6.
    $first = $this->wallets->purchase($this->wallet, 3, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));
    $second = $this->wallets->purchase($this->wallet, 3, 'pkg:masodik', Carbon::parse('2026-05-10T00:00:00Z'));
    $third = $this->wallets->purchase($this->wallet, 3, 'pkg:harmadik', Carbon::parse('2026-05-10T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    $order = DB::table('token_allocations')
        ->join('token_transactions', 'token_transactions.id', '=', 'token_allocations.transaction_id')
        ->where('token_transactions.kind', 'expiry')
        ->orderBy('token_transactions.sequence')
        ->pluck('token_allocations.lot_id')
        ->all();

    expect($order)->toBe([$first->id, $second->id, $third->id]);
});

it('a LEJÁRAT is átlépés — a küszöb alá csúszva szól', function () {
    // A lejárat pont akkor viszi a küszöb alá a vevőt, amikor az már nem
    // használja a terméket: nincs következő fogyasztás, ami a figyelmeztetést
    // kiváltaná. Aki csak a fogyasztásnál jelez, annak ez a vevő némán fogy el.
    Queue::fake();

    DB::table('token_wallets')->where('id', $this->wallet)->update(['low_balance_threshold' => 50]);

    // NÉGY lejáró tétel, nem egy: a lejáratás tételenként külön tranzakcióban
    // fut, tehát az „egyszer szól" állítást csak több tétel méri. Egy tétellel
    // a teszt akkor is zöld lenne, ha a jelzés minden tételnél kimenne.
    $this->wallets->purchase($this->wallet, 40, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 40, 'pkg:masodik', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 40, 'pkg:harmadik', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 40, 'pkg:negyedik', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 10, 'pkg:orok');

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    $announced = DB::table('outbox_events')->where('name', 'token.balance_low')->get();

    expect($this->wallets->balance($this->wallet))->toBe(10)
        ->and($announced)->toHaveCount(1)
        // Az ELSŐ átlépésnél, nem a végállapotnál: a vevő akkor tudja meg,
        // amikor a küszöb alá esik, nem akkor, amikor már mindene elfogyott.
        ->and(json_decode((string) $announced->first()->payload, true)['balance'])->toBe(50);
});

it('a lejárat AUDITBA kerül — ez az egyetlen írás, ami ellenszolgáltatás nélkül vesz el', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-05-10T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    $row = DB::table('audit_logs')->where('action', 'token_wallet.expired')->first();

    expect($row)->not->toBeNull()
        ->and((array) json_decode((string) $row->changes, true))
        ->toHaveKey('quantity')
        ->and(json_decode((string) $row->changes, true)['quantity'])->toBe(10);
});

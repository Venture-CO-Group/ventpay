<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\ConsumptionKeyReused;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A versenyhelyzetek, amikre az index dönt.
 *
 * Ezek az ágak szekvenciális hívással SOHA nem futnak le: az előzetes
 * ellenőrzés előbb elkapja a duplikátumot, és a helyreállító ág, ami pont a
 * versenyre íródott, érintetlen marad. Egy review már talált itt halott kódot —
 * a `catch` maga is hibára futott, mert Postgresben a bukott INSERT az EGÉSZ
 * tranzakciót abortálja (SQLSTATE 25P02). A hívó 500-at kapott, és
 * újrapróbálkozáskor másodszor is fizetett.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;
    $this->wallets = app(TokenWallets::class);
});

afterEach(function () {
    Carbon::setTestNow();

    // A hook a kapcsolaton marad; elsütve hagyva többé nem avatkozik be.
    if (isset($this->raceArmed)) {
        $this->raceArmed->fired = true;
    }
});

/**
 * Egyszer fut le, közvetlenül az első `$needle`-t tartalmazó lekérdezés UTÁN.
 *
 * Utána, nem előtte, és ez nem részletkérdés: a versenytárs írásának a savepont
 * MEGNYITÁSA ELŐTT kell megtörténnie. Egy `beforeExecuting` hook a beszúrásra
 * már a savepointon belül szólalna meg, a visszagörgetés a versenytárs sorát is
 * elvinné, és a teszt azt bizonyítaná, hogy nincs verseny.
 *
 * Amit ezek a tesztek bizonyítanak: a SAVEPOINT-helyreállítást. A beavatkozás
 * ugyanazon a kapcsolaton, ugyanabban a tranzakcióban ír, tehát a „győztes"
 * sora nem azért látszik, mert commitolt, hanem mert a saját írásunk. Hogy egy
 * MÁSIK munkamenet commitolt sora látszik-e a mi már megnyitott tranzakciónkból
 * — vagyis az izolációs szint kérdése —, azt ez a fájl nem méri; azt külön
 * processzekkel kell ellenőrizni, és a review meg is tette (READ COMMITTED
 * alatt látszik).
 *
 * A listenerről nem lehet leiratkozni, ezért a beavatkozás egy tesztenként
 * nullázott jelzőn is múlik. A jelző az `$interference` HÍVÁSA ELŐTT áll át,
 * különben a beavatkozás saját írása újra elsütné magát.
 */
function tokenRace(string $needle, callable $interference): void
{
    $armed = new stdClass;
    $armed->fired = false;

    test()->raceArmed = $armed;

    DB::listen(function (QueryExecuted $query) use ($armed, $needle, $interference): void {
        if ($armed->fired || ! str_contains($query->sql, $needle)) {
            return;
        }

        $armed->fired = true;
        $interference();
    });
}

it('KÉT egyszerre nyitott tárcából egy lesz', function () {
    // Mindkét szál „még nincs tárca"-t lát. Az index dönt; a vesztes nem
    // hibával tér vissza, hanem a győztes tárcájával — különben az első
    // fogyasztás egy külső szolgáltatásnál 500-zal esne el.
    tokenRace('select * from "token_wallets" where "customer_id"', function (): void {
        DB::table('token_wallets')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer,
            'product_key' => 'ventsign',
            'balance' => 7,
            'overdraft_limit' => 0,
            'low_balance_threshold' => null,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    });

    $wallet = $this->wallets->open($this->customer, 'ventsign');

    // A győztesé, nem egy frissen kitalált üresé.
    expect($wallet->balance)->toBe(7);
    expect(DB::table('token_wallets')->count())->toBe(1);
});

it('UGYANAZ a kulcs egyszerre kétszer is EGYSZER von le', function () {
    $wallet = $this->wallets->open($this->customer, 'ventsign')->id;
    $this->wallets->purchase($wallet, 100, 'pkg:starter');

    // A versenytárs a mi beszúrásunk ELŐTT ér be ugyanazzal a kulccsal. A mi
    // INSERT-ünk az egyedi indexbe ütközik — és innen nincs visszaút, ha a
    // beszúrás nem savepointon fut: az olvasás, ami a győztes sorát venné elő,
    // maga is elbukna.
    $winner = (string) Str::uuid();

    tokenRace('for update', function () use ($winner, $wallet): void {
        DB::table('token_transactions')->insert([
            'id' => $winner,
            'tenant_id' => $this->tenant->id,
            'wallet_id' => $wallet,
            'amount' => -1,
            'kind' => 'consumption',
            'consumption_key' => 'ventsign:envelope_9f3a',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    });

    $movement = $this->wallets->consume($wallet, 1, 'ventsign:envelope_9f3a');

    // A győztes mozgása, nem egy második terhelés.
    expect($movement->id)->toBe($winner);
    expect(DB::table('token_transactions')->where('kind', 'consumption')->count())->toBe(1);
});

it('és a versenyben BEÉRT idegen kulcs sem szolgáltatás ingyen', function () {
    $wallet = $this->wallets->open($this->customer, 'ventsign')->id;
    $other = $this->wallets->open($this->customer, 'ventmail')->id;
    $this->wallets->purchase($wallet, 100, 'pkg:starter');

    // Ugyanaz a kulcs, de a versenytárs a MÁSIK tárcára írta. Az indexnek ez
    // ütközés, nekünk hívói hiba: a győztes mozgását visszaadva ezt a tárcát
    // senki nem terhelte volna meg.
    tokenRace('for update', function () use ($other): void {
        DB::table('token_transactions')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'wallet_id' => $other,
            'amount' => -1,
            'kind' => 'consumption',
            'consumption_key' => 'ventsign:envelope_9f3a',
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    });

    expect(fn () => $this->wallets->consume($wallet, 1, 'ventsign:envelope_9f3a'))
        ->toThrow(ConsumptionKeyReused::class);

    expect($this->wallets->balance($wallet))->toBe(100);
});

it('a KÖZBEN elköltött tételt nem járatja le', function () {
    $wallet = $this->wallets->open($this->customer, 'ventsign')->id;
    $this->wallets->purchase($wallet, 10, 'pkg:starter', Carbon::parse('2026-05-05T23:59:59+02:00'));

    // A pásztázás 10 maradékot látott. Mire a zárhoz érünk, egy párhuzamos
    // fogyasztás a lejárt tételt MÁR LEÍRTA (a fogyasztás a zárja alatt
    // elévülteti a lejárt tételeket, spec 16.2 — és a lejárt tokent el nem
    // költheti, tehát ő maga elutasítódik). A zár alatti újraolvasás nélkül a
    // pásztázás ugyanazt a tíz tokent másodszor is leírná: a tárca a vevő
    // valódi egyenlege alá csúszna, és a tíz token kétszer lenne bevétel.
    //
    // A teszt korábban egy lejárt tétel ELKÖLTÉSÉVEL idézte elő a versenyt —
    // pont azzal, amit a spec tilt, és amit a fogyasztás már nem enged.
    tokenRace('for update', function () use ($wallet): void {
        try {
            $this->wallets->consume($wallet, 10, 'ventsign:envelope_9f3a');
        } catch (InsufficientTokens) {
        }
    });

    Carbon::setTestNow(Carbon::parse('2026-05-08T10:00:00+02:00'));

    $expired = $this->wallets->expire(Carbon::now());

    expect($expired)->toBe(0);
    expect($this->wallets->balance($wallet))->toBe(0);
    expect(DB::table('token_transactions')->where('kind', 'expiry')->count())->toBe(1);
    expect(DB::table('token_transactions')->where('kind', 'consumption')->count())->toBe(0);
});

it('EGY tétel bukása nem viszi magával a többit', function () {
    $wallet = $this->wallets->open($this->customer, 'ventsign')->id;
    $this->wallets->purchase($wallet, 10, 'pkg:first', Carbon::parse('2026-05-05T23:59:59+02:00'));
    $this->wallets->purchase($wallet, 20, 'pkg:second', Carbon::parse('2026-05-06T23:59:59+02:00'));

    Log::spy();

    // Az első tétel leírása elszáll. Per-tételes elkapás nélkül a hiba az
    // EGÉSZ futást megállítaná, és ugyanazok a tételek buknának el minden
    // éjjel — a második tétel soha nem járna le.
    tokenRace('insert into "token_allocations"', function (): void {
        throw new RuntimeException('a lot that will not be written off');
    });

    Carbon::setTestNow(Carbon::parse('2026-05-08T10:00:00+02:00'));

    $expired = $this->wallets->expire(Carbon::now());

    expect($expired)->toBe(20);
    expect($this->wallets->balance($wallet))->toBe(10);

    Log::shouldHaveReceived('error')->withArgs(
        fn (string $message): bool => str_contains($message, 'could not be expired')
    )->once();
});

it('ha egy lejárt tétel leírása fogyasztáskor elbukik, a fogyasztás nem 500, és a lejárt tokent akkor sem költi el', function () {
    $wallet = $this->wallets->open($this->customer, 'ventsign')->id;
    $expiredLot = $this->wallets->purchase($wallet, 10, 'pkg:old', Carbon::parse('2026-05-05T23:59:59+02:00'))->id;
    $liveLot = $this->wallets->purchase($wallet, 20, 'pkg:new', Carbon::parse('2026-06-30T23:59:59+02:00'))->id;

    Carbon::setTestNow(Carbon::parse('2026-05-08T10:00:00+02:00'));
    Log::spy();

    // The lapse's write-off is refused once — the first allocation insert of
    // the consumption is the lapse's.
    tokenRace('insert into "token_allocations"', function (): void {
        throw new RuntimeException('a lot that will not be written off');
    });

    // 30 on the balance, but 10 of it expired: 20 spendable, and a refusal
    // is a refusal (409), not a server error.
    expect(fn () => $this->wallets->consume($wallet, 25, 'ventsign:envelope_big'))
        ->toThrow(InsufficientTokens::class);

    tokenRace('insert into "token_allocations"', function (): void {
        throw new RuntimeException('a lot that will not be written off');
    });

    $movement = $this->wallets->consume($wallet, 15, 'ventsign:envelope_small');

    // All fifteen from the live lot; the expired one is untouched.
    expect(DB::table('token_allocations')->where('transaction_id', $movement->id)->pluck('amount', 'lot_id')->all())
        ->toBe([$liveLot => 15])
        ->and((int) DB::table('token_allocations')->where('lot_id', $expiredLot)->sum('amount'))->toBe(0);
});

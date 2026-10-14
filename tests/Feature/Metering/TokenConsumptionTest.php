<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\ConsumptionKeyReused;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 16.1: „Ugyanaz a kulcs kétszer nem von le kétszer. **Ez a
 * legfontosabb szabály az egész modulban.**"
 *
 * Nem véletlenül: a fogyasztást egy külső szolgáltatás jelenti — egy lezárt
 * aláírás, egy elküldött üzenet —, és az ilyen jelentés újrajátszódik. Egy
 * webhook, ami háromszor érkezik meg, három tokenbe kerülne, és a vevő azt
 * látná, hogy a csomagja harmadannyit ér.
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

it('a vásárlás növeli az egyenleget', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');

    expect($this->wallets->balance($this->wallet))->toBe(100);
});

it('a fogyasztás csökkenti', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');

    expect($this->wallets->balance($this->wallet))->toBe(99);
});

it('UGYANAZ a kulcs kétszer NEM von le kétszer', function () {
    // A modul legfontosabb szabálya.
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');

    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');

    expect($this->wallets->balance($this->wallet))->toBe(99)
        ->and(DB::table('token_transactions')->where('kind', 'consumption')->count())->toBe(1);
});

it('és az ismételt hívás ugyanazt a MOZGÁST adja vissza, nem hibát', function () {
    // A hívó appnak nem kell tudnia, hogy ez az első jelentés-e. Egy kivétel
    // arra kényszerítené, hogy megkülönböztesse a duplikátumot a valódi
    // hibától — és a legtöbb hívó ezt rosszul teszi.
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');

    $first = $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');
    $second = $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_9f3a');

    expect($second->id)->toBe($first->id);
});

it('KÜLÖNBÖZŐ kulcs viszont kétszer von le', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');

    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_a');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_b');

    expect($this->wallets->balance($this->wallet))->toBe(98);
});

it('NULLA egyenlegnél nem megy negatívba — megáll', function () {
    // Spec 16.4: a hívó app dönt, blokkol vagy vásárlást ajánl. Egy csendben
    // negatívba csúszó egyenleg azt jelentené, hogy a szolgáltatás ingyen
    // fut, amíg valaki észre nem veszi.
    expect(fn () => $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_a'))
        ->toThrow(InsufficientTokens::class);

    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and(DB::table('token_transactions')->count())->toBe(0);
});

it('a RÉSZBEN fedezett fogyasztás sem megy át félig', function () {
    $this->wallets->purchase($this->wallet, 3, 'pkg:starter');

    expect(fn () => $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a'))
        ->toThrow(InsufficientTokens::class);

    expect($this->wallets->balance($this->wallet))->toBe(3);
});

it('az OVERDRAFT csak explicit engedéllyel, a limitig', function () {
    $this->wallets->allowOverdraft($this->wallet, 10);

    $this->wallets->consume($this->wallet, 8, 'ventsign:envelope_a');

    expect($this->wallets->balance($this->wallet))->toBe(-8);

    // A limiten túl viszont ugyanúgy megáll.
    expect(fn () => $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_b'))
        ->toThrow(InsufficientTokens::class);
});

it('az adatbázis is őrzi a limitet, nem csak az alkalmazás', function () {
    expect(fn () => DB::table('token_wallets')->where('id', $this->wallet)->update(['balance' => -1]))
        ->toThrow(QueryException::class);
});

it('a mozgásokat nem lehet átírni', function () {
    $this->wallets->purchase($this->wallet, 10, 'pkg:starter');

    expect(fn () => DB::table('token_transactions')->update(['amount' => 1_000]))
        ->toThrow(QueryException::class);
});

it('a materializált egyenleg MEGEGYEZIK a mozgások összegével', function () {
    // Spec 16.1: az egyenleg származtatott, és materializált nézetben
    // cache-elt. A kettő eltérése az a hiba, amit senki nem vesz észre, amíg
    // valaki ki nem számolja kézzel.
    $this->wallets->purchase($this->wallet, 1_000, 'pkg:big');

    foreach (range(1, 200) as $i) {
        $amount = random_int(1, 5);

        try {
            $this->wallets->consume($this->wallet, $amount, 'ventsign:envelope_'.$i);
        } catch (InsufficientTokens) {
            $this->wallets->purchase($this->wallet, 500, 'pkg:topup_'.$i);
        }
    }

    $derived = (int) DB::table('token_transactions')->where('wallet_id', $this->wallet)->sum('amount');

    expect($this->wallets->balance($this->wallet))->toBe($derived);
});

it('a FOGYASZTÁS a legrégebbi tételből von le — FIFO', function () {
    // A lejárat ezen áll: enélkül a „legrégebbi tokenek járnak le" állítás
    // becslés, nem tény.
    $first = $this->wallets->purchase($this->wallet, 10, 'pkg:elso', Carbon::parse('2026-06-01T00:00:00Z'));
    $second = $this->wallets->purchase($this->wallet, 10, 'pkg:masodik', Carbon::parse('2026-07-01T00:00:00Z'));

    $consumption = $this->wallets->consume($this->wallet, 12, 'ventsign:envelope_a');

    $allocations = DB::table('token_allocations')
        ->where('transaction_id', $consumption->id)
        ->pluck('amount', 'lot_id')
        ->all();

    expect($allocations[$first->id])->toBe(10)
        ->and($allocations[$second->id])->toBe(2);
});

it('NEM LÉTEZŐ tárcára nem talál ki egyenleget', function () {
    expect(fn () => $this->wallets->find((string) Str::uuid()))
        ->toThrow(InvalidArgumentException::class);
});

it('nulla vagy negatív mennyiséget nem lehet vásárolni', function () {
    // Egy „nulla token vásárlás" sor a kimutatásban vásárlásnak látszik, és
    // semmit nem jelent; egy negatív pedig fogyasztás vásárlásnak álcázva.
    expect(fn () => $this->wallets->purchase($this->wallet, 0, 'pkg:semmi'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->wallets->purchase($this->wallet, -5, 'pkg:negativ'))
        ->toThrow(InvalidArgumentException::class);
});

it('nulla vagy negatív mennyiséget nem lehet fogyasztani', function () {
    // Egy negatív fogyasztás jóváírás lenne, kulcs-ellenőrzés nélkül.
    expect(fn () => $this->wallets->consume($this->wallet, 0, 'ventsign:envelope_a'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->wallets->consume($this->wallet, -5, 'ventsign:envelope_b'))
        ->toThrow(InvalidArgumentException::class);
});

it('kulcs NÉLKÜL nincs fogyasztás — üres sztringgel sem', function () {
    // Kulcs nélkül nincs idempotencia, és a spec ezt nevezi a modul
    // legfontosabb szabályának. Aki nem tudja megnevezni, miért von le, az még
    // nem döntötte el, mit számláz.
    $this->wallets->purchase($this->wallet, 10, 'pkg:starter');

    expect(fn () => $this->wallets->consume($this->wallet, 1, '   '))
        ->toThrow(InvalidArgumentException::class);
});

it('az overdraft-limit nem lehet negatív', function () {
    expect(fn () => $this->wallets->allowOverdraft($this->wallet, -10))
        ->toThrow(InvalidArgumentException::class);
});

it('a tárca nyitása IDEMPOTENS', function () {
    $again = $this->wallets->open($this->customer, 'ventsign');

    expect($again->id)->toBe($this->wallet)
        ->and(DB::table('token_wallets')->count())->toBe(1);
});

it('termékenként KÜLÖN tárca', function () {
    // Egy ventSign-token nem ventStudio-token: egy közös egyenlegből a vevő
    // aláírásokra költené a tárhelyét.
    $other = $this->wallets->open($this->customer, 'ventstudio');

    expect($other->id)->not->toBe($this->wallet);

    $this->wallets->purchase($this->wallet, 10, 'pkg:sign');

    expect($this->wallets->balance($other->id))->toBe(0);
});

it('ugyanaz a kulcs MÁSIK tárcára nem ingyen szolgáltatás', function () {
    // A kulcs névtere a bérlő, nem a tárca. Ugyanaz a kulcs egy másik tárcára
    // nem duplikált jelentés, hanem hívói hiba — a korábbi mozgással
    // válaszolva nulla token fogyna, és a szolgáltatás ingyen menne ki.
    $other = $this->wallets->open($this->customer, 'ventstudio')->id;

    $this->wallets->purchase($this->wallet, 100, 'pkg:sign');
    $this->wallets->purchase($other, 100, 'pkg:studio');

    $this->wallets->consume($this->wallet, 1, 'shared:key');

    expect(fn () => $this->wallets->consume($other, 50, 'shared:key'))
        ->toThrow(ConsumptionKeyReused::class);

    expect($this->wallets->balance($other))->toBe(100);
});

it('ugyanaz a kulcs MÁS mennyiséggel sem nyelődik el csendben', function () {
    // Idempotenciaként védhető lenne, programozói hibaként viszont némán
    // elveszne — egy termék, ami minden használatra ugyanazt a kulcsot küldi,
    // pontosan egyszer lenne kiszámlázva. Valaha.
    $this->wallets->purchase($this->wallet, 100, 'pkg:sign');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_a');

    expect(fn () => $this->wallets->consume($this->wallet, 90, 'ventsign:envelope_a'))
        ->toThrow(ConsumptionKeyReused::class);

    expect($this->wallets->balance($this->wallet))->toBe(99);
});

it('az OVERDRAFTOT a következő vásárlás fedezi', function () {
    // Enélkül a fedezetlenül elköltött token nem tartozik egyetlen tételhez
    // sem: az új tétel érintetlennek látszik, a lejárat pedig olyan tokeneket
    // ír le, amiket a vevő már elhasznált — mínuszba tolva a tárcát, és
    // ugyanazt a tokent kétszer könyvelve bevételnek.
    $this->wallets->allowOverdraft($this->wallet, 10);
    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a');

    $lot = $this->wallets->purchase($this->wallet, 10, 'pkg:fedezet', Carbon::parse('2026-06-01T00:00:00Z'));

    expect($this->wallets->balance($this->wallet))->toBe(5);

    // A tételből öt már a korábbi fogyasztásé.
    $allocated = (int) DB::table('token_allocations')->where('lot_id', $lot->id)->sum('amount');

    expect($allocated)->toBe(5);
});

it('és a lejárat csak a TÉNYLEG megmaradtat írja le', function () {
    $this->wallets->allowOverdraft($this->wallet, 10);
    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a');
    $this->wallets->purchase($this->wallet, 10, 'pkg:fedezet', Carbon::parse('2026-06-01T00:00:00Z'));

    Carbon::setTestNow(Carbon::parse('2026-06-02T10:00:00+02:00'));
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    // Öt maradt, öt járt le — nem tíz.
    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and((int) DB::table('token_transactions')->where('kind', 'expiry')->value('amount'))->toBe(-5);
});

it('a FEDEZETLEN fogyasztásokat sorban fedezi, ameddig a vásárlás ér', function () {
    // Három overdraft-fogyasztás, és egy vásárlás, ami csak másfelet fedez.
    // A maradék fedezetlen marad — a következő vásárlás dolga. Kitalálni rá
    // fedezetet azt jelentené, hogy egy tétel többet ad ki, mint amennyi rajta
    // van, és a lejáratás negatív maradékot látna.
    $this->wallets->allowOverdraft($this->wallet, 100);
    $this->wallets->consume($this->wallet, 30, 'ventsign:a');
    $this->wallets->consume($this->wallet, 30, 'ventsign:b');
    $this->wallets->consume($this->wallet, 30, 'ventsign:c');

    $a = DB::table('token_transactions')->where('consumption_key', 'ventsign:a')->value('id');
    $b = DB::table('token_transactions')->where('consumption_key', 'ventsign:b')->value('id');

    $lot = $this->wallets->purchase($this->wallet, 40, 'pkg:small');

    // Tételenként, nem összegben. A puszta összeg (40) a FORDÍTOTT sorrendre is
    // teljesülne — `c => 30, b => 10` ugyanúgy negyven —, tehát az
    // `unbackedConsumptions()` rendezését nem mérné semmi. A régebbi adósságot
    // kell fedeznie a friss tokennek, mint mindenhol máshol ebben a modulban.
    $allocated = DB::table('token_allocations')
        ->where('lot_id', $lot->id)
        ->pluck('amount', 'transaction_id')
        ->map(fn ($amount): int => (int) $amount)
        ->all();

    expect($allocated)->toBe([(string) $a => 30, (string) $b => 10]);
    expect($this->wallets->balance($this->wallet))->toBe(-50);

    // Egy tételből soha nem allokálunk többet, mint amennyi rajta van.
    $onLot = DB::table('token_allocations')
        ->selectRaw('lot_id, sum(amount) as taken')
        ->groupBy('lot_id')
        ->get();

    foreach ($onLot as $row) {
        $amount = (int) DB::table('token_transactions')->where('id', $row->lot_id)->value('amount');
        expect((int) $row->taken)->toBeLessThanOrEqual($amount);
    }
});

it('NEM LÉTEZŐ tárcát nem lehet feltölteni sem megterhelni', function () {
    $ghost = (string) Str::uuid();

    expect(fn () => $this->wallets->purchase($ghost, 10, 'pkg:starter'))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->wallets->consume($ghost, 1, 'ventsign:envelope_9f3a'))
        ->toThrow(InvalidArgumentException::class);

    // És nem hagyott maga után mozgást.
    expect(DB::table('token_transactions')->where('wallet_id', $ghost)->count())->toBe(0);
});

it('az ALLOKÁCIÓK is egyensúlyban maradnak, nem csak az egyenleg', function () {
    // A „materializált egyenleg megegyezik a mozgások összegével" teszt akkor
    // is zöld maradna, ha az `allocate()`-et és a `settleOverdraft()`-ot
    // teljesen kivennénk: az egyenleg a mozgásokból jön, az allokációktól
    // függetlenül. Pontosan ez volt a B4 hibaosztálya — az egyenleg jó volt,
    // az allokációk rosszak, és a lejáratás számolt belőlük.
    //
    // Három invariáns, amit egyik korábbi teszt sem mond ki:
    //   (a) egy tételből soha nem allokálunk többet, mint amennyi rajta van;
    //   (b) egy fogyasztásra soha nem allokálunk többet, mint a nagysága;
    //   (c) nyitott tétel és fedezetlen fogyasztás SOHA nem létezik egyszerre —
    //       ez az, ami a `settleOverdraft()` helyességét egyáltalán kimondja.
    $this->wallets->allowOverdraft($this->wallet, 200);
    $this->wallets->purchase($this->wallet, 300, 'pkg:base', Carbon::parse('2026-06-01T00:00:00Z'));

    // Először a nevezetes alak, kézzel: a tétel kiürül, a fogyasztás
    // overdraftra megy, és jön egy vásárlás, aminek ki kell fizetnie. Ha ez
    // csak a véletlen sorozatra maradna, a teszt háromból egyszer akkor is
    // zöld lenne, ha a `settleOverdraft()` egyáltalán nem létezne — mérve.
    $this->wallets->consume($this->wallet, 300, 'ventsign:drain');
    $this->wallets->consume($this->wallet, 150, 'ventsign:overdraft');
    $this->wallets->purchase($this->wallet, 200, 'pkg:rescue', Carbon::parse('2026-06-01T00:00:00Z'));

    // A véletlen sorozat rögzített maggal fut: a hiba, amit talál,
    // reprodukálható, nem minden századik CI-futáson bukkan elő.
    mt_srand(20260917);

    // Lépésenként, nem csak a végén. A végállapotban `unbacked` nulla — ott a
    // (c) invariáns ÜRESEN igaz, a bal oldala eleve hamis. Pont azok a köztes
    // állapotok maradnának ki, ahol az állítás megkülönböztetne: mérve tíz ilyen
    // van a százhúszból.
    $check = function () {
        $lots = DB::table('token_transactions as t')
            ->where('t.wallet_id', $this->wallet)
            ->where('t.kind', 'purchase')
            ->selectRaw('t.id, t.amount, coalesce((select sum(a.amount) from token_allocations a where a.lot_id = t.id), 0) as taken')
            ->get();

        foreach ($lots as $lot) {
            // (a)
            expect((int) $lot->taken)->toBeLessThanOrEqual((int) $lot->amount);
            expect((int) $lot->taken)->toBeGreaterThanOrEqual(0);
        }

        $spends = DB::table('token_transactions as t')
            ->where('t.wallet_id', $this->wallet)
            ->whereIn('t.kind', ['consumption', 'expiry'])
            ->selectRaw('t.id, t.amount, coalesce((select sum(a.amount) from token_allocations a where a.transaction_id = t.id), 0) as backed')
            ->get();

        $unbacked = 0;

        foreach ($spends as $spend) {
            // (b)
            expect((int) $spend->backed)->toBeLessThanOrEqual(-(int) $spend->amount);
            $unbacked += -(int) $spend->amount - (int) $spend->backed;
        }

        $open = $lots->sum(fn (object $lot): int => (int) $lot->amount - (int) $lot->taken);

        // (c): fedezetlen fogyasztás csak akkor maradhat, ha egyetlen tételen
        // sincs már szabad token. A kettő együtt azt jelentené, hogy egy
        // vásárlás nem fizette ki az adósságot, amit fedeznie kellett volna —
        // és a lejáratás olyan tokent írna le, amit a vevő már elköltött.
        expect($unbacked > 0 && $open > 0)->toBeFalse();
    };

    $check();

    foreach (range(1, 120) as $i) {
        $roll = mt_rand(1, 10);

        if ($roll <= 6) {
            try {
                $this->wallets->consume($this->wallet, mt_rand(1, 40), 'ventsign:envelope_'.$i);
            } catch (InsufficientTokens) {
                // Elutasítva, nyom nélkül — ez is ellenőrzött állapot.
            }

            $check();

            continue;
        }

        if ($roll <= 9) {
            $this->wallets->purchase(
                $this->wallet,
                mt_rand(1, 120),
                'pkg:topup_'.$i,
                Carbon::now()->addDays(mt_rand(1, 30)),
            );

            $check();

            continue;
        }

        Carbon::setTestNow(Carbon::now()->addDays(mt_rand(1, 12)));
        $this->wallets->expire(Carbon::now());
        $check();
    }

    // És az egyenleg is stimmel, ugyanabban a futásban.
    $derived = (int) DB::table('token_transactions')->where('wallet_id', $this->wallet)->sum('amount');
    expect($this->wallets->balance($this->wallet))->toBe($derived);
});

it('az audit nyom MEGMONDJA, hány tokenről volt szó', function () {
    // A mezőnév `quantity`, nem `tokens` — és ez nem stílus. Az audit
    // redakciója SUBSTRINGGEL illeszt, a tiltólistán rajta van a `token`, tehát
    // egy `tokens` nevű mező `[redacted]`-ként íródna ki. A nyom akkor azt
    // mondaná, hogy történt egy terhelés a `ventsign:envelope_9f3a` kulcsra,
    // ISMERETLEN mennyiséggel: pontosan az az egy szám hiányozna, amiért a sor
    // egyáltalán megszületett. Az `audit_logs` append-only, DELETE grant nincs
    // rá, és nyolc évig áll — visszamenőleg javíthatatlan.
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');
    $this->wallets->consume($this->wallet, 7, 'ventsign:envelope_9f3a');

    $credited = DB::table('audit_logs')->where('action', 'token_wallet.credited')->value('changes');
    $debited = DB::table('audit_logs')->where('action', 'token_wallet.debited')->value('changes');

    expect(json_decode((string) $credited, true))
        ->toBe(['quantity' => 100, 'reference' => 'pkg:starter'])
        ->and(json_decode((string) $debited, true))
        ->toBe(['quantity' => 7, 'consumption_key' => 'ventsign:envelope_9f3a']);
});

it('az OVERDRAFT-kapcsoló nyomot hagy, és ismeretlen tárcán megáll', function () {
    // A modul legsúlyosabb pénzügyi kapcsolója: mögötte a szolgáltatás ingyen
    // fut, amíg valaki észre nem veszi. Nyom nélkül billentve nem lehetne
    // megmondani, ki engedte meg és mikor.
    $this->wallets->allowOverdraft($this->wallet, 250);

    $row = DB::table('audit_logs')->where('action', 'token_wallet.overdraft_changed')->first();

    expect($row)->not->toBeNull()
        ->and(json_decode((string) $row->changes, true))
        ->toBe(['overdraft_limit' => [0, 250]]);

    // Egy elgépelt azonosítóra az `update()` nulla sort érint, a `void` visszatérés
    // pedig ezt sikernek mutatná.
    expect(fn () => $this->wallets->allowOverdraft((string) Str::uuid(), 100))
        ->toThrow(InvalidArgumentException::class);
});

it('SZÜLETÉSÉTŐL lejárt tételt nem lehet venni', function () {
    // Egy elgépelt év — 2026 a 2027 helyett — azt jelentené, hogy a vevő
    // kifizeti a csomagot, a hajnali futás teljesen leírja, és az esemény
    // szerint „lejárt". A végpont validációja mellett a domain is megáll,
    // mert a számlázási folyamat is fog tételt venni.
    expect(fn () => $this->wallets->purchase($this->wallet, 10, 'pkg:halott', Carbon::now()->subDay()))
        ->toThrow(InvalidArgumentException::class);

    expect(fn () => $this->wallets->purchase($this->wallet, 10, 'pkg:most', Carbon::now()))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('token_transactions')->count())->toBe(0);
});

<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
    $this->context->bind($this->tenant->id);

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

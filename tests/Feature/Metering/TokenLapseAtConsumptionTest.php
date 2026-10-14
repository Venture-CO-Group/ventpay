<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 16.2: a lejárt token elévül. NEM az éjszakai söprés dönti el,
 * hanem a lejárat napja.
 *
 * A hiba, amit ez megfog: a fogyasztás a söprés ELŐTT lejárt, de még le nem
 * írt tételből is levont. Ha a söprés késik vagy elbukik, a vevő olyan tokent
 * költ el, ami már nem az övé — és a 2300 → 4200 átvezetés rossz jogcímen
 * (fogyasztásként, nem elévülésként) történik.
 *
 * A javítás: a fogyasztás a pénztárca zárja alatt ELŐBB leírja a lejárt
 * tételeket, és csak utána nézi a fedezetet. Az elévülés akkor is megmarad, ha
 * a fogyasztást végül fedezethiány miatt elutasítja.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->tenant = Tenant::create(['slug' => 'lapse', 'name' => 'Lapse', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;
    $this->wallets = app(TokenWallets::class);
    $this->wallet = $this->wallets->open($this->customer, 'ventsign')->id;
});

afterEach(fn () => Carbon::setTestNow());

it('lejárt, de még le nem söpört tételből NEM lehet fogyasztani', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));

    // The sweep has not run.
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    expect(fn () => $this->wallets->consume($this->wallet, 50, 'ventsign:envelope_late'))
        ->toThrow(InsufficientTokens::class);

    expect(DB::table('token_transactions')->where('kind', 'consumption')->count())->toBe(0);
});

it('az elutasított fogyasztás UTÁN is elévül a lejárt tétel — a leírás nem gurul vissza', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    try {
        $this->wallets->consume($this->wallet, 50, 'ventsign:envelope_late');
    } catch (InsufficientTokens) {
    }

    expect($this->wallets->balance($this->wallet))->toBe(0)
        ->and((int) DB::table('token_transactions')->where('kind', 'expiry')->value('amount'))->toBe(-100)
        ->and(DB::table('outbox_events')->where('name', 'token_wallet.expired')->count())->toBe(1);
});

it('a fogyasztás az ÉLŐ tételből von le; a lejárt maradék elévülésként megy, nem fogyasztásként', function () {
    $old = $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'))->id;
    $live = $this->wallets->purchase($this->wallet, 100, 'pkg:hosszu', Carbon::parse('2026-07-01T00:00:00Z'))->id;
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    $movement = $this->wallets->consume($this->wallet, 80, 'ventsign:envelope_ok');

    $taken = DB::table('token_allocations')->where('transaction_id', $movement->id)->pluck('amount', 'lot_id')->all();

    expect($taken)->toBe([$live => 80])
        ->and($this->wallets->balance($this->wallet))->toBe(20)
        ->and((int) DB::table('token_transactions')->where('kind', 'expiry')->value('amount'))->toBe(-100)
        ->and((int) DB::table('token_allocations')->where('lot_id', $old)->sum('amount'))->toBe(100);
});

it('a lazy leírás után a söprés nem ír le még egyszer', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 100, 'pkg:hosszu', Carbon::parse('2026-07-01T00:00:00Z'));
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    $this->wallets->consume($this->wallet, 10, 'ventsign:envelope_ok');
    $this->artisan('ventpay:expire-tokens')->assertSuccessful();

    expect(DB::table('token_transactions')->where('kind', 'expiry')->count())->toBe(1)
        ->and($this->wallets->balance($this->wallet))->toBe(90);
});

it('a lejárat napja inkluzív a fogyasztásnál is — ugyanaz a határ, mint a söprésé', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));
    Carbon::setTestNow(Carbon::parse('2026-05-10T00:00:00Z'));

    expect(fn () => $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_edge'))
        ->toThrow(InsufficientTokens::class);
});

it('egy lejárt tétel elévülése a küszöb alá csúszva EGYSZER szól, nem kétszer', function () {
    DB::table('token_wallets')->where('id', $this->wallet)->update(['low_balance_threshold' => 50]);
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));
    $this->wallets->purchase($this->wallet, 40, 'pkg:hosszu', Carbon::parse('2026-07-01T00:00:00Z'));
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    $this->wallets->consume($this->wallet, 10, 'ventsign:envelope_ok');

    expect(DB::table('outbox_events')->where('name', 'token.balance_low')->count())->toBe(1);
});

it('overdrafttal sem lehet lejárt tokent elkölteni — a keret a le nem járt egyenleghez adódik', function () {
    $this->wallets->allowOverdraft($this->wallet, 30);
    $this->wallets->purchase($this->wallet, 100, 'pkg:rovid', Carbon::parse('2026-05-10T00:00:00Z'));
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00+02:00'));

    expect(fn () => $this->wallets->consume($this->wallet, 31, 'ventsign:envelope_over'))
        ->toThrow(InsufficientTokens::class);

    $this->wallets->consume($this->wallet, 30, 'ventsign:envelope_within');

    expect($this->wallets->balance($this->wallet))->toBe(-30);
});

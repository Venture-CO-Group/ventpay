<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 16.3: `token.balance_low` a küszöb átlépésekor.
 *
 * ÁTLÉPÉSKOR, nem minden fogyasztásnál. Egy figyelmeztetés, ami minden
 * alkalommal megjön, a fiók normál állapotává válik, és onnantól senki nem
 * olvassa el — a token pedig egyszer csak elfogy.
 */
beforeEach(function () {
    Queue::fake();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    config()->set('ventpay.tokens.low_balance_threshold', 10);

    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;
    $this->wallets = app(TokenWallets::class);
    $this->wallet = $this->wallets->open($this->customer, 'ventsign')->id;
});

function low_balance_events(): int
{
    return DB::table('outbox_events')->where('name', 'token.balance_low')->count();
}

it('a küszöb ALÁ lépve szól', function () {
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');
    $this->wallets->consume($this->wallet, 3, 'ventsign:envelope_a');

    expect(low_balance_events())->toBe(1);
});

it('a küszöb FÖLÖTT nem szól', function () {
    $this->wallets->purchase($this->wallet, 100, 'pkg:starter');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_a');

    expect(low_balance_events())->toBe(0);
});

it('a küszöb alatt maradva NEM szól újra', function () {
    // Ez a szabály lényege: az alacsony egyenleg egy ÁTLÉPÉS, nem egy állapot,
    // amit minden fogyasztásnál újra be kell jelenteni.
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');

    foreach (range(1, 5) as $i) {
        $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_'.$i);
    }

    expect(low_balance_events())->toBe(1);
});

it('feltöltés után ÚJRA szól, ha megint lefogy', function () {
    // A feltöltés visszaviszi a vonal fölé; a következő átlépés megint hír.
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');
    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a');

    $this->wallets->purchase($this->wallet, 100, 'pkg:topup');
    $this->wallets->consume($this->wallet, 100, 'ventsign:envelope_b');

    expect(low_balance_events())->toBe(2);
});

it('küszöb nélküli tárca nem szól', function () {
    config()->set('ventpay.tokens.low_balance_threshold', null);

    $wallet = $this->wallets->open($this->customer, 'ventstudio')->id;

    $this->wallets->purchase($wallet, 5, 'pkg:starter');
    $this->wallets->consume($wallet, 5, 'ventstudio:usage_a');

    expect(low_balance_events())->toBe(0);
});

it('az esemény megmondja, MENNYI maradt', function () {
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');
    $this->wallets->consume($this->wallet, 4, 'ventsign:envelope_a');

    $payload = json_decode(
        (string) DB::table('outbox_events')->where('name', 'token.balance_low')->value('payload'),
        true
    );

    expect($payload['balance'])->toBe(8)
        ->and($payload['threshold'])->toBe(10);
});

it('a küszöbre PONTOSAN ráálló egyenleg is alacsony', function () {
    // A határeset: „küszöb alatt" vagy „küszöbnél"? A tesztek eddig 9-re és
    // 8-ra mentek, 10-re soha — a viselkedés eldöntetlen volt. A küszöb az a
    // pont, ahol szólni kell: elérve már szólunk.
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');
    $this->wallets->consume($this->wallet, 2, 'ventsign:envelope_a');

    expect($this->wallets->balance($this->wallet))->toBe(10)
        ->and(low_balance_events())->toBe(1);
});

it('az EGY TOKENES feltöltés nem élesíti újra a riasztást', function () {
    // Ha minden vásárlás visszaállítaná a jelzőt, egy sor apró feltöltés
    // újra és újra riasztana — pont azt a zajt termelve, amit a mező
    // megelőzni hivatott.
    $this->wallets->purchase($this->wallet, 12, 'pkg:starter');
    $this->wallets->consume($this->wallet, 5, 'ventsign:envelope_a');

    expect(low_balance_events())->toBe(1);

    // Hét a küszöb alatt marad.
    $this->wallets->purchase($this->wallet, 1, 'pkg:apro');
    $this->wallets->consume($this->wallet, 1, 'ventsign:envelope_b');

    expect(low_balance_events())->toBe(1);
});

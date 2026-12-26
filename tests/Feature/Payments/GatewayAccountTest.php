<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Payments\Infrastructure\GatewayCustomerReferences;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
});

function gateway_account(array $overrides = []): string
{
    $id = (string) Str::uuid();

    DB::table('gateway_accounts')->insert($overrides + [
        'id' => $id,
        'tenant_id' => test()->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

it('a tábla EGYETLEN oszlopa sem tarthat titkot', function () {
    // Ez nem stílus: a spec 21.2 szerint a kulcs ide, `@venture/kms`
    // borítékkal titkosítva tartozna — a kms viszont nem él. Amíg nem, a titok
    // env-ből jön, és ez a tábla csak azt tartja nyilván, MELYIK fiókról van
    // szó. Egy „ideiglenes" titkos oszlop itt a legrosszabb hely a platform
    // szabályának megszegésére.
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'gateway_accounts')
        ->pluck('column_name')
        ->all();

    // Fehérlista, nem tiltólista: egy `credential` vagy `sk` nevű oszlop
    // átmenne a tiltólistán, és pont az a fajta név, amit valaki jóhiszeműen
    // ad. Ami ide kerül, azt ki kell mondani.
    sort($columns);

    expect($columns)->toBe([
        // The tenant's chosen gateway per world (owner decision, 2026-11-01).
        'active',
        'created_at', 'credential_source', 'display_name', 'external_account_id',
        'id', 'last_check_outcome', 'last_checked_at', 'livemode', 'new_charges_stopped_at',
        // A `reasons` row's id (#108 (a)) — a reference, not a secret.
        'new_charges_stopped_reason_ref', 'provider', 'tenant_id', 'updated_at', 'verified_at',
        'webhook_endpoint_id',
    ]);
});

it('egy tenantnak egy szolgáltatónál egy fiókja van', function () {
    gateway_account();

    expect(fn () => gateway_account(['external_account_id' => 'acct_masik']))
        ->toThrow(QueryException::class);
});

it('ismeretlen szolgáltatót nem fogad el', function () {
    expect(fn () => gateway_account(['provider' => 'barion']))->toThrow(QueryException::class);
});

it('a hitelesítő forrása env vagy kms lehet — a kms az M7.8b óta él (ADR 0014)', function () {
    // The `kms` source arrived with the sealed secret tables (HUMAN-QUEUE #22, #183); anything else is still refused.
    expect(fn () => gateway_account(['credential_source' => 'kms']))->not->toThrow(QueryException::class);
    expect(fn () => gateway_account(['credential_source' => 'database']))->toThrow(QueryException::class);
});

it('másik tenant fiókja nem látszik', function () {
    gateway_account();

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(DB::table('gateway_accounts')->count())->toBe(0);
});

it('a fiók megmondja, éles-e — hogy a teszt kulcs éles fiókon látható legyen', function () {
    $id = gateway_account(['livemode' => true]);

    /** @var object{livemode: bool} $row */
    $row = DB::table('gateway_accounts')->where('id', $id)->first();

    expect($row->livemode)->toBeTrue();
});

it('a teszt világ hívása az éles fiókot nem találja, és a kulcs-fiók eltérés hangos hiba', function () {
    // A tábla azért létezik, hogy ez az eltérés megtalálható legyen. Ha senki
    // nem olvassa vissza, a tábla csak egy szándékot dokumentál. U2b óta a
    // fiók világonként egy, és a hívás csak a kötött világ fiókját látja.
    gateway_account(['livemode' => true]);

    $accounts = app(GatewayAccounts::class);

    expect(fn () => $accounts->assertUsable('stripe', credentialIsLive: false))
        ->toThrow(RuntimeException::class, 'for the test world');

    // Az éles világban az éles fiók megvan; teszt kulccsal hangos hiba, éles
    // kulccsal átmegy.
    app(TenantContext::class)->runFor(app(TenantContext::class)->id(), function () use ($accounts): void {
        expect(fn () => $accounts->assertUsable('stripe', credentialIsLive: false))->toThrow(RuntimeException::class, 'takes real money')
            ->and($accounts->assertUsable('stripe', credentialIsLive: true))->toBeNull();
    }, Mode::Live);
});

it('fiók nélkül nem indul hívás', function () {
    $accounts = app(GatewayAccounts::class);

    expect(fn () => $accounts->assertUsable('stripe', credentialIsLive: false))
        ->toThrow(RuntimeException::class);
});

it('a szolgáltatói ügyfél-hivatkozás csak a kötött világ fiókjával él — fiók nélkül hangos hiba', function () {
    gateway_account(['livemode' => false]);

    $references = app(GatewayCustomerReferences::class);

    app(TenantContext::class)->runFor(app(TenantContext::class)->id(), function () use ($references): void {
        expect(fn () => $references->customerOf('cus_Pr0beCustomer01'))
            ->toThrow(RuntimeException::class, 'account on record for this world');
    }, Mode::Live);
});

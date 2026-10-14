<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/**
 * A3 (ADR 0004 §9, HUMAN-QUEUE #134): a teszt világ a Számlázz.hu TESZT
 * fiókján számláz, a saját kulcsával és a saját (TEST) sorszám-előtagjával —
 * az éles kulcsot SOHA nem éri el, bármit mondanak a kapcsolók. Kulcs nélkül
 * a NullInvoicer marad, ahogy eddig.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'eles-agent-kulcs');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
});

function test_account_ok(): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>TEST-2026-1</szamlaszam>'
        .'<szamlanetto>31000</szamlanetto><szamlabrutto>31000</szamlabrutto><pdf>JVBERi0xLjQK</pdf></xmlszamlavalasz>';
}

it('a világ meghajtója: teszt kulcs nélkül null, kulccsal szamlazz; az éles a beállított', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', '');
    expect(InvoicerFactory::driverFor(Mode::Test))->toBe('null')
        ->and(InvoicerFactory::driverFor(Mode::Live))->toBe('szamlazz');

    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');
    expect(InvoicerFactory::driverFor(Mode::Test))->toBe('szamlazz');
});

it('teszt kulcs nélkül a teszt világ a NullInvoicerrel számláz, az éles kapcsolótól függetlenül', function () {
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', '');
    Http::preventStrayRequests();

    $result = $this->context->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), Mode::Test);

    expect($result->number)->toStartWith('NULL-INV-')
        ->and($result->isFiscal)->toBeFalse();
});

it('teszt kulccsal a teszt világ a teszt fiókon számláz, TEST előtaggal — kikapcsolt INVOICING_LIVE mellett is', function () {
    config()->set('ventpay.live.invoicing', false);
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');
    Http::fake(['szamlazz.example/*' => Http::response(test_account_ok())]);

    $result = $this->context->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), Mode::Test);

    expect($result->number)->toBe('TEST-2026-1');
    Http::assertSent(function (Request $request): bool {
        expect($request->body())->toContain('teszt-fiok-kulcs')
            ->and($request->body())->not->toContain('eles-agent-kulcs')
            ->and($request->body())->toContain('<szamlaszamElotag>TEST</szamlaszamElotag>');

        return true;
    });
});

it('az éles világ az éles kulccsal, előtag nélkül, és csak INVOICING_LIVE mellett', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');
    config()->set('ventpay.live.invoicing', false);

    expect(fn () => $this->context->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), Mode::Live))
        ->toThrow(LiveDriverDisabled::class);

    config()->set('ventpay.live.invoicing', true);
    Http::fake(['szamlazz.example/*' => Http::response(test_account_ok())]);

    $this->context->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), Mode::Live);

    Http::assertSent(function (Request $request): bool {
        expect($request->body())->toContain('eles-agent-kulcs')
            ->and($request->body())->not->toContain('teszt-fiok-kulcs')
            ->and($request->body())->not->toContain('szamlaszamElotag');

        return true;
    });
});

it('a register-invoicer-account a teszt világban a teszt fiókot veszi fel, és a null fiók helyére lépteti', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');
    $this->context->runFor($this->tenant->id, fn () => DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Null', 'created_at' => now(), 'updated_at' => now(),
    ]), Mode::Test);

    $this->artisan('ventpay:register-invoicer-account', ['tenant' => 'alpha'])
        ->expectsOutputToContain('szamlazz invoicer account registered and activated')
        ->assertSuccessful();

    $active = $this->context->runFor($this->tenant->id, fn () => DB::table('invoicer_accounts')->where('active', true)->get(['provider', 'livemode']), Mode::Test);

    expect($active)->toHaveCount(1)
        ->and($active[0]->provider)->toBe('szamlazz')
        ->and((bool) $active[0]->livemode)->toBeFalse();

    // Másodszor: semmi új.
    $this->artisan('ventpay:register-invoicer-account', ['tenant' => 'alpha'])
        ->expectsOutputToContain('already active')
        ->assertSuccessful();
});

it('világonként egy aktív számlázó: a teszt és az éles fiók egyszerre aktív lehet', function () {
    $insert = fn (bool $live) => DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz',
        'active' => true, 'livemode' => $live, 'display_name' => 'X', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->context->runFor($this->tenant->id, function () use ($insert): void {
        $insert(false);
        $insert(true);

        expect(fn () => $insert(false))->toThrow(QueryException::class, 'one_active_per_world');
    }, Mode::Test);
});

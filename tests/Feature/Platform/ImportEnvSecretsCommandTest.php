<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b, P15 (ADR 0014; owner decision 2026-12-26): `ventpay:secrets:import-env` moves the
 * deployment's environment keys into sealed rows of ONE tenant's accounts — with the same
 * door as the admin (the key's world, the provider's identity read), idempotently, and
 * without ever printing a key. The environment keys stay as the fallback for one release
 * after the import; the removal is a later release.
 */
const IMPORT_CANARY = 'canary5d90ab13e7';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_'.IMPORT_CANARY);
    config()->set('ventpay.payments.stripe.live_secret', '');
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'agent-'.IMPORT_CANARY);
    config()->set('ventpay.invoicing.szamlazz.agent_key', '');
    $this->sealer = bind_in_memory_sealer();

    $this->tenant = Tenant::create(['slug' => 'imp-env', 'name' => 'Owner Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->external = 'acct_1Oq1aB2eZvKYlo2C';
    $this->gatewayId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->gatewayId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe', 'external_account_id' => $this->external,
        'livemode' => false, 'credential_source' => 'env', 'display_name' => 'Owner', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->invoicerId = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->invoicerId, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz', 'active' => true, 'livemode' => false,
        'display_name' => 'Számlázz', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->answerId = $this->external;
    Http::fake(fn (Request $request) => str_contains($request->url(), 'stripe.com')
        ? Http::response(['id' => $this->answerId, 'object' => 'account'])
        : Http::response('<?xml version="1.0"?><xmlszamlavalasz><sikeres>true</sikeres></xmlszamlavalasz>'));

    $this->run = function (array $options = []): array {
        $code = Artisan::call('ventpay:secrets:import-env', ['tenant' => 'imp-env'] + $options);

        return [$code, Artisan::output()];
    };
});

it('(P15) imports the test world\'s Stripe and Számlázz.hu keys into sealed rows, with the admin\'s own door', function () {
    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)
        ->and(DB::table('gateway_account_secrets')->where('account_id', $this->gatewayId)->count())->toBe(1)
        ->and(DB::table('invoicer_account_secrets')->where('account_id', $this->invoicerId)->count())->toBe(1)
        ->and(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('credential_source'))->toBe('kms')
        ->and(DB::table('invoicer_accounts')->where('id', $this->invoicerId)->value('credential_source'))->toBe('kms')
        ->and($output)->toContain('gateway')->toContain('imported')->not->toContain(IMPORT_CANARY);

    expect(DB::table('audit_logs')->where('action', 'connector_secret.replaced')->count())->toBe(2);
});

it('(P15) is idempotent: a stored key is never overwritten, a second run changes and audits nothing', function () {
    ($this->run)();
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_a_newer_env_key');
    $audited = DB::table('audit_logs')->count();

    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)->and($output)->toContain('already stored')
        ->and(DB::table('audit_logs')->count())->toBe($audited)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(1);
});

it('(P15) refuses a live key in the test slot, a key of another account, and says why — nothing imported, a failing exit', function () {
    config()->set('ventpay.payments.stripe.secret', 'sk_'.'live_'.IMPORT_CANARY);
    [$code, $output] = ($this->run)(['--provider' => 'stripe']);

    expect($code)->toBe(1)->and($output)->toContain('live_key_in_test_mode')->not->toContain(IMPORT_CANARY);

    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_'.IMPORT_CANARY);
    $this->answerId = 'acct_somebody_else';
    [$code, $output] = ($this->run)(['--provider' => 'stripe']);

    expect($code)->toBe(1)->and($output)->toContain('account_mismatch')
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('(P15) skips what has no environment key or no account, and a provider can be chosen', function () {
    config()->set('ventpay.payments.stripe.secret', '');
    [$code, $output] = ($this->run)();

    expect($code)->toBe(0)->and($output)->toContain('no environment key')
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and(DB::table('invoicer_account_secrets')->count())->toBe(1);

    DB::table('invoicer_accounts')->where('id', $this->invoicerId)->update(['active' => false]);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_'.IMPORT_CANARY);
    [, $output] = ($this->run)(['--provider' => 'szamlazz']);

    expect($output)->toContain('no active account');
});

it('(P3) with no usable ring it writes nothing and says so', function () {
    bind_in_memory_sealer(available: false);

    [$code, $output] = ($this->run)();

    expect($code)->toBe(1)->and($output)->toContain('sealer_unavailable')
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('names an unknown tenant, and refuses the live world while its switch is off', function () {
    expect(Artisan::call('ventpay:secrets:import-env', ['tenant' => 'nope']))->toBe(1);

    [$code, $output] = ($this->run)(['--mode' => 'live']);

    expect($code)->toBe(1)->and($output)->toContain('live');
});

it('(P15) leaves an account whose stored key was removed alone — the environment key is not its own', function () {
    ($this->run)();
    DB::table('gateway_account_secrets')->where('account_id', $this->gatewayId)->delete();
    $audited = DB::table('audit_logs')->count();

    [$code, $output] = ($this->run)(['--provider' => 'stripe']);

    expect($code)->toBe(0)->and($output)->toContain('removed')->toContain('left as it is')
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and(DB::table('audit_logs')->count())->toBe($audited);
});

it('(P15) never touches another tenant\'s account, even one of the same provider and world', function () {
    $other = Tenant::create(['slug' => 'imp-other', 'name' => 'Other Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreign = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $foreign, 'tenant_id' => $other->id, 'provider' => 'stripe', 'external_account_id' => 'acct_foreign_tenant',
        'livemode' => false, 'credential_source' => 'env', 'display_name' => 'Other', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    ($this->run)();

    app(TenantContext::class)->bind($other->id, Mode::Test);
    expect(DB::table('gateway_accounts')->where('id', $foreign)->value('credential_source'))->toBe('env');
});

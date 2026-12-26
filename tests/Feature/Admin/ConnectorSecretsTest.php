<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b, P5-P7, P13 (ADR 0014): the owner's write of a connector secret over HTTP.
 * Write-only: the value is in the request and in the sealed row, and nowhere
 * else — not in a response, a flash, an Inertia prop, a log, the audit, the
 * idempotency store. A canary value is searched for in all of them, and in
 * every table of the database.
 */
const KEY_CANARY = 'canary9b2e41f7a6';

beforeEach(function () {
    Queue::fake();
    Log::spy();
    Http::preventStrayRequests();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', '');
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    $this->sealer = bind_in_memory_sealer();

    $this->tenant = Tenant::create(['slug' => 'con-sec', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->external = 'acct_1Oq1aB2eZvKYlo2C';
    $this->gatewayId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->gatewayId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe', 'external_account_id' => $this->external,
        'livemode' => false, 'credential_source' => 'env', 'display_name' => 'Alpha sandbox', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->invoicerId = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->invoicerId, 'tenant_id' => $this->tenant->id, 'provider' => 'szamlazz', 'active' => true, 'livemode' => false,
        'display_name' => 'Számlázz', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->answerId = $this->external;
    Http::fake(function (Request $request) {
        return str_contains($request->url(), 'stripe.com')
            ? Http::response(['id' => $this->answerId, 'object' => 'account'])
            : Http::response('<?xml version="1.0"?><xmlszamlavalasz><sikeres>true</sikeres></xmlszamlavalasz>');
    });

    $this->session = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->put = fn (string $path, array $body, string $role = 'owner', ?string $key = null, bool $json = false) => $this
        ->withSession(($this->session)($role))
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->{$json ? 'postJson' : 'post'}($path, $body);
    $this->gatewayPath = fn (string $suffix = 'secret') => "/admin/connectors/gateways/{$this->gatewayId}/{$suffix}";
    $this->invoicerPath = fn (string $suffix = 'secret') => "/admin/connectors/invoicers/{$this->invoicerId}/{$suffix}";
    $this->goodBody = ['api_key' => 'rk_'.'test_'.KEY_CANARY, 'reason' => 'First key entered from the admin.'];
});

it('(P7) the owner enters a gateway key: sealed, the account on kms, the outcome flashed — and the page says so', function () {
    ($this->put)(($this->gatewayPath)(), $this->goodBody)->assertRedirect('/admin/connectors')
        ->assertSessionHas('connectorWritten', 'secret_replaced')
        ->assertSessionHas('connectorTested.outcome', 'ok');

    expect(DB::table('gateway_account_secrets')->where('account_id', $this->gatewayId)->count())->toBe(1)
        ->and(DB::table('gateway_accounts')->where('id', $this->gatewayId)->value('credential_source'))->toBe('kms');

    $props = $this->withSession(($this->session)('owner'))->get('/admin/connectors')->viewData('page')['props'];
    expect($props['secrets']['available'])->toBeTrue()
        ->and($props['secrets']['accounts'][$this->gatewayId])->toMatchArray(['source' => 'kms', 'set' => true, 'setBy' => 'sso-anna'])
        ->and($props['secrets']['accounts'][$this->invoicerId])->toMatchArray(['source' => 'env', 'set' => false]);
});

it('(P7) the owner enters an invoicer key', function () {
    ($this->put)(($this->invoicerPath)(), ['agent_key' => 'agent-'.KEY_CANARY, 'reason' => 'Own account key.'])->assertRedirect('/admin/connectors')
        ->assertSessionHas('connectorWritten', 'secret_replaced');

    expect(DB::table('invoicer_account_secrets')->where('account_id', $this->invoicerId)->count())->toBe(1);
});

it('(P7) nobody below the owner writes; nothing is stored', function (string $role) {
    ($this->put)(($this->gatewayPath)(), $this->goodBody, $role)->assertForbidden();
    ($this->put)(($this->invoicerPath)(), ['agent_key' => 'agent-'.KEY_CANARY, 'reason' => 'x'], $role)->assertForbidden();
    ($this->put)(($this->gatewayPath)('secret/remove'), ['reason' => 'x'], $role)->assertForbidden();

    expect(DB::table('gateway_account_secrets')->count() + DB::table('invoicer_account_secrets')->count())->toBe(0);
})->with(['admin', 'finance', 'support', 'readonly']);

it('(P7) an account of another tenant is not found — and a non-uuid is no route', function () {
    $other = Tenant::create(['slug' => 'con-sec-b', 'name' => 'B', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreign = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $foreign, 'tenant_id' => $other->id, 'provider' => 'stripe', 'external_account_id' => 'acct_other', 'livemode' => false,
        'credential_source' => 'env', 'display_name' => 'B', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    ($this->put)("/admin/connectors/gateways/{$foreign}/secret", $this->goodBody, json: true)->assertNotFound();
    ($this->put)('/admin/connectors/gateways/not-a-uuid/secret', $this->goodBody)->assertNotFound();

    expect(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('(P8) the refusals have their statuses for a JSON client — 422, 409, 503 — and a code the screen translates for a web form', function (string $arrange, array $body, int $status, string $code) {
    match ($arrange) {
        'other_account' => $this->answerId = 'acct_somebody_else',
        'no_ring' => bind_in_memory_sealer(available: false),
        default => null,
    };

    $response = ($this->put)(($this->gatewayPath)(), $body + ['reason' => 'A reason.'], json: true);
    $response->assertStatus($status);
    expect($response->json('code') ?? $response->json('type'))->toContain($code);

    // The same write from the form: back to the screen, the code in the account's own bag.
    $web = ($this->put)(($this->gatewayPath)(), $body + ['reason' => 'A reason.']);
    $web->assertRedirect('/admin/connectors')->assertSessionHasErrorsIn("gateway-{$this->gatewayId}", ['connector' => $code]);

    expect(DB::table('gateway_account_secrets')->count())->toBe(0);
})->with([
    'live key in the test world' => ['none', ['api_key' => 'sk_'.'live_'.KEY_CANARY], 422, 'live_key_in_test_mode'],
    'not a key' => ['none', ['api_key' => 'definitely not a key'], 422, 'invalid_key'],
    'another account' => ['other_account', ['api_key' => 'rk_'.'test_'.KEY_CANARY], 422, 'account_mismatch'],
    'no usable ring' => ['no_ring', ['api_key' => 'rk_'.'test_'.KEY_CANARY], 503, 'sealer_unavailable'],
]);

it('(P9) the live world is refused with a 409 while PAYMENTS_LIVE is off', function () {
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    $live = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $live, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe', 'external_account_id' => $this->external, 'livemode' => true,
        'credential_source' => 'env', 'display_name' => 'Alpha live', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $session = ($this->session)('owner') + [AdminScope::MODE_SESSION_KEY => 'live'];
    $this->withSession($session)->withHeader('Idempotency-Key', (string) Str::uuid())
        ->postJson("/admin/connectors/gateways/{$live}/secret", ['api_key' => 'sk_'.'live_'.KEY_CANARY, 'reason' => 'Going live later.'])
        ->assertStatus(409);

    expect(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('the form needs both fields: a missing key or reason is a validation error in the account bag, and nothing is flashed back', function () {
    $response = ($this->put)(($this->gatewayPath)(), ['api_key' => 'rk_'.'test_'.KEY_CANARY, 'reason' => '']);

    $response->assertSessionHasErrorsIn("gateway-{$this->gatewayId}", 'reason');
    // (P5) `old()` input never carries the value: the field is on the do-not-flash list.
    expect(json_encode(session()->all()))->not->toContain(KEY_CANARY);

    ($this->put)(($this->invoicerPath)(), ['agent_key' => '', 'reason' => 'x'])->assertSessionHasErrorsIn("invoicer-{$this->invoicerId}", 'agent_key');
});

it('(P5) the do-not-flash list names the secret fields', function () {
    $dontFlash = (fn () => $this->dontFlash)->call(app(ExceptionHandler::class));

    expect($dontFlash)->toContain('api_key')->toContain('agent_key');
});

it('(P6) the value is nowhere: responses, session, props, logs, audit, idempotency store, or any table', function () {
    ($this->put)(($this->gatewayPath)(), $this->goodBody)->assertRedirect();
    ($this->put)(($this->gatewayPath)(), ['api_key' => 'sk_'.'live_'.KEY_CANARY, 'reason' => 'Refused one.'])->assertRedirect();
    ($this->put)(($this->invoicerPath)(), ['agent_key' => 'agent-'.KEY_CANARY, 'reason' => 'An invoicer key.'])->assertRedirect();
    $page = $this->withSession(($this->session)('owner'))->get('/admin/connectors');

    expect($page->getContent())->not->toContain(KEY_CANARY)
        ->and(json_encode(session()->all()))->not->toContain(KEY_CANARY);

    foreach (DB::select("select c.relname from pg_class c where c.relnamespace = 'public'::regnamespace and c.relkind = 'r' and has_table_privilege(c.oid, 'select')") as $table) {
        $name = $table->relname;

        if ($name === 'migrations') {
            continue;
        }

        $rows = DB::select("select t::text as row from {$name} t");
        expect(json_encode($rows))->not->toContain(KEY_CANARY, "table {$name} holds the secret");
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('info');
    Log::shouldNotHaveReceived('debug');
});

it('(P13) the same Idempotency-Key with the same key is a replay; with another key it is key reuse (422)', function () {
    $key = (string) Str::uuid();

    $first = ($this->put)(($this->gatewayPath)(), $this->goodBody, key: $key);
    $again = ($this->put)(($this->gatewayPath)(), $this->goodBody, key: $key);

    $again->assertHeader('Idempotent-Replay', 'true');
    expect($first->getStatusCode())->toBe($again->getStatusCode())
        ->and(DB::table('audit_logs')->where('action', 'connector_secret.replaced')->count())->toBe(1);

    ($this->put)(($this->gatewayPath)(), ['api_key' => 'rk_'.'test_other'] + $this->goodBody, key: $key)->assertStatus(422);
});

it('(P13) the idempotency store keeps a KEYED digest of a secret request, never a plain hash of it', function () {
    $keys = [];
    foreach (['base64:'.base64_encode(str_repeat('a', 32)), 'base64:'.base64_encode(str_repeat('b', 32))] as $appKey) {
        config()->set('app.key', $appKey);
        $key = (string) Str::uuid();
        ($this->put)(($this->gatewayPath)(), $this->goodBody, key: $key);
        $keys[] = DB::table('idempotency_keys')->where('idempotency_key', $key)->value('request_hash');
    }

    expect($keys[0])->not->toBe($keys[1]);
});

it('(P3) with no usable ring the screen says so and the form is closed — no crash', function () {
    bind_in_memory_sealer(available: false);

    $props = $this->withSession(($this->session)('owner'))->get('/admin/connectors')->assertOk()->viewData('page')['props'];

    expect($props['secrets']['available'])->toBeFalse()->and($props['secrets']['reason'])->toBe('key_ring');
});

it('removing a key: the owner, a reason, audited, the account left without a credential', function () {
    ($this->put)(($this->gatewayPath)(), $this->goodBody);

    ($this->put)(($this->gatewayPath)('secret/remove'), ['reason' => 'The tenant left.'])->assertRedirect('/admin/connectors')
        ->assertSessionHas('connectorWritten', 'secret_removed');

    expect(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'connector_secret.removed')->count())->toBe(1);

    ($this->put)(($this->gatewayPath)('secret/remove'), ['reason' => ''])->assertSessionHasErrorsIn("gateway-{$this->gatewayId}", 'reason');
});

it('(P8) a key stored for an inactive invoicer account says so: no connection test ran, and the page does not claim one did', function () {
    DB::table('invoicer_accounts')->where('id', $this->invoicerId)->update(['active' => false]);

    ($this->put)(($this->invoicerPath)(), ['agent_key' => 'agent-'.KEY_CANARY, 'reason' => 'Key for the standby account.'])->assertRedirect('/admin/connectors')
        ->assertSessionHas('connectorWritten', 'secret_replaced_untested')
        ->assertSessionMissing('connectorTested');
});

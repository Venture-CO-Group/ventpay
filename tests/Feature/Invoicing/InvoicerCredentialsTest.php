<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/*
 * M7.8b, P4/P7/P11/P12 for the invoicer (ADR 0014): the Számlázz.hu agent key of
 * the ACTIVE invoicer account of a world — stored sealed, or the environment key
 * for an account that never stored one; nothing, fail-closed, for a stored key
 * that will not open. No live probe: a Számlázz.hu key has no mode prefix, so the
 * guards are the live switch, the per-world slot and the audit (owner decision, 2026-12-26).
 */
function invoicer_rejection(callable $write): string
{
    try {
        $write();
    } catch (CredentialRejected $e) {
        return $e->reason;
    }

    return 'none';
}

function credential_szamlazz_ok(): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>TEST-2026-1</szamlaszam>'
        .'<szamlanetto>31000</szamlanetto><szamlabrutto>31000</szamlabrutto><pdf>JVBERi0xLjQK</pdf></xmlszamlavalasz>';
}

beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'live-env-key');
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', '');
    config()->set('ventpay.live.invoicing', false);
    Http::preventStrayRequests();
    $this->sealer = bind_in_memory_sealer();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'inv-cred', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    app(CurrentActor::class)->bind(AuditActor::member('sso-anna'), ['owner']);

    $this->account = function (bool $live = false, bool $active = true, string $source = 'env', string $provider = 'szamlazz'): string {
        $id = (string) Str::uuid();
        DB::table('invoicer_accounts')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'provider' => $provider, 'active' => $active, 'livemode' => $live,
            'credential_source' => $source, 'display_name' => 'Számlázó', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
    $this->store = function (string $accountId, string $key, bool $live = false): string {
        $sealed = $this->sealer->seal(new Secret($key), new SecretBinding($this->tenant->id, Mode::fromLivemode($live), SecretBinding::INVOICER, $accountId, 'agent_key'));
        DB::table('invoicer_account_secrets')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'livemode' => $live, 'account_id' => $accountId, 'slot' => 'agent_key',
            'sealed' => $sealed, 'kid' => $this->sealer->keyIdOf($sealed), 'key_mode' => $live ? 'live' : 'test', 'set_by_sub' => 'sso-anna',
            'set_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('invoicer_accounts')->where('id', $accountId)->update(['credential_source' => 'kms']);

        return $sealed;
    };
    $this->issue = fn (Mode $mode = Mode::Test) => $this->context->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()), $mode);
    $this->bodies = [];
    Http::fake(function (Request $request) {
        $this->bodies[] = $request->body();

        return Http::response(credential_szamlazz_ok());
    });
    $this->replace = fn (string $account, string $key, string $reason = 'Rotating the key.') => app(InvoicerCredentials::class)->replace($account, 'agent_key', new Secret($key), $reason);
});

it('(P4) the environment key serves an account that never stored one — and the stored key wins', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'test-env-key');
    $account = ($this->account)();

    ($this->issue)();
    ($this->store)($account, 'stored-test-key');
    ($this->issue)();

    expect($this->bodies[0])->toContain('test-env-key')
        ->and($this->bodies[1])->toContain('stored-test-key')->and($this->bodies[1])->not->toContain('test-env-key');
});

it('(P4) a stored key alone makes the test world issue through szamlazz, with no environment test key', function () {
    expect(InvoicerFactory::driverFor(Mode::Test))->toBe('null');

    ($this->store)(($this->account)(), 'stored-test-key');

    expect(InvoicerFactory::driverFor(Mode::Test))->toBe('szamlazz');
    ($this->issue)();
    expect($this->bodies[0])->toContain('stored-test-key');
});

it('(P4) a stored key that will not open stops the issue: nothing is sent, the environment key is not used', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'test-env-key');
    $this->sealer->forget(($this->store)(($this->account)(), 'stored-test-key'));

    expect(fn () => ($this->issue)())->toThrow(InvoicerUnavailable::class);
    Http::assertNothingSent();
});

it('(P4) an account whose key was removed issues nothing — the environment key is not its own', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'test-env-key');
    ($this->account)(source: 'kms');

    expect(fn () => ($this->issue)())->toThrow(InvoicerUnavailable::class);
    Http::assertNothingSent();
});

it('(P4) only the ACTIVE account\'s key is used, and never the other world\'s', function () {
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'test-env-key');
    ($this->store)(($this->account)(active: false), 'inactive-key');
    ($this->account)();
    $live = ($this->account)(live: true);
    ($this->store)($live, 'live-stored-key', live: true);

    ($this->issue)();

    expect($this->bodies[0])->toContain('test-env-key')->and($this->bodies[0])->not->toContain('inactive-key')->and($this->bodies[0])->not->toContain('live-stored-key');
});

it('(P7) only the owner; an account of this tenant and world; a reason', function () {
    $account = ($this->account)();
    $other = ($this->account)(live: true);

    expect(invoicer_rejection(fn () => ($this->replace)($account, 'new-key')))->toBe('none');

    app(CurrentActor::class)->bind(AuditActor::member('sso-bela'), ['finance']);
    expect(fn () => ($this->replace)($account, 'new-key'))->toThrow(NotAllowed::class);

    app(CurrentActor::class)->bind(AuditActor::member('sso-anna'), ['owner']);
    expect(fn () => ($this->replace)($other, 'new-key'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->replace)($account, 'new-key', ' '))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->replace)((string) Str::uuid(), 'new-key'))->toThrow(InvalidArgumentException::class);
});

it('(P8) the live world is written only while INVOICING_LIVE is on; a blank or malformed key is invalid_key', function () {
    $this->context->bind($this->tenant->id, Mode::Live);
    $live = ($this->account)(live: true);

    expect(invoicer_rejection(fn () => ($this->replace)($live, 'new-key')))->toBe('live_world_disabled');

    config()->set('ventpay.live.invoicing', true);
    $this->context->bind($this->tenant->id, Mode::Test);
    $test = ($this->account)();

    foreach (['   ', "two\nlines", str_repeat('k', 300)] as $bad) {
        expect(invoicer_rejection(fn () => ($this->replace)($test, $bad)))->toBe('invalid_key');
    }

    expect(DB::table('invoicer_account_secrets')->count())->toBe(0);
});

it('a provider other than szamlazz is unsupported', function () {
    $account = ($this->account)(provider: 'null');

    expect(invoicer_rejection(fn () => ($this->replace)($account, 'new-key')))->toBe('provider_unsupported');
});

it('(P3) with no usable ring the write is refused', function () {
    bind_in_memory_sealer(available: false);
    $szamlazz = ($this->account)(active: false);
    expect(invoicer_rejection(fn () => ($this->replace)($szamlazz, 'new-key')))->toBe('sealer_unavailable');
});

it('(P11, P12) a good key is sealed, the account moves to kms, the active account is connection-tested with it, and the audit holds no value', function () {
    $account = ($this->account)();
    $key = 'canary-agent-9d41';

    $outcome = ($this->replace)($account, $key);
    $row = DB::table('invoicer_account_secrets')->where('account_id', $account)->first();

    expect($outcome->value)->toBe('ok')
        ->and($row->key_mode)->toBe('test')->and($row->set_by_sub)->toBe('sso-anna')->and($row->sealed)->not->toContain($key)
        ->and(DB::table('invoicer_accounts')->where('id', $account)->value('credential_source'))->toBe('kms')
        ->and(DB::table('invoicer_accounts')->where('id', $account)->value('last_check_outcome'))->toBe('ok')
        ->and($this->bodies)->toHaveCount(1)->and($this->bodies[0])->toContain($key);

    $audit = DB::table('audit_logs')->where('action', 'connector_secret.replaced')->get();
    expect($audit)->toHaveCount(1)
        ->and(array_keys(json_decode((string) $audit[0]->changes, true)))->toEqualCanonicalizing(['slot', 'key_mode', 'kid', 'previous_source', 'reason_ref', 'world', 'provider'])
        ->and(json_encode($audit[0]))->not->toContain($key)->and(json_encode($audit[0]))->not->toContain(hash('sha256', $key));
    foreach (['audit_logs', 'invoicer_accounts', 'invoicer_account_secrets', 'reasons'] as $table) {
        expect(json_encode(DB::table($table)->get()))->not->toContain($key);
    }
});

it('a key stored for an account that is not active is sealed but not connection-tested', function () {
    ($this->account)();
    $spare = ($this->account)(active: false);

    expect(($this->replace)($spare, 'spare-key')->value)->toBe('not_configured')
        ->and($this->bodies)->toBe([])
        ->and(DB::table('invoicer_account_secrets')->where('account_id', $spare)->exists())->toBeTrue();
});

it('removing the key leaves the account without a credential, audited, and idempotent', function () {
    $account = ($this->account)();
    ($this->replace)($account, 'canary-agent-9d41');

    app(InvoicerCredentials::class)->remove($account, 'The account was closed.');
    app(InvoicerCredentials::class)->remove($account, 'Again.');

    expect(DB::table('invoicer_account_secrets')->count())->toBe(0)
        ->and(DB::table('invoicer_accounts')->where('id', $account)->value('credential_source'))->toBe('kms')
        ->and(DB::table('audit_logs')->where('action', 'connector_secret.removed')->count())->toBe(1)
        ->and(fn () => ($this->issue)())->toThrow(InvoicerUnavailable::class);
});

it('(P4) a sealed value copied from another account\'s row into the active account\'s row does not open — fail closed', function () {
    $active = ($this->account)();
    $inactive = ($this->account)(active: false);
    ($this->store)($active, 'agent-active');
    $foreign = ($this->store)($inactive, 'agent-foreign');
    DB::table('invoicer_account_secrets')->where('account_id', $active)->update(['sealed' => $foreign]);

    expect(fn () => ($this->issue)())->toThrow(InvoicerUnavailable::class);
    expect($this->bodies)->toBe([]);
});

it('(P12) a ring that is usable but refuses to seal is refused as sealer_unavailable — and audited as a rejection, without a value', function () {
    $this->sealer->failSeals = true;
    $account = ($this->account)();

    expect(invoicer_rejection(fn () => ($this->replace)($account, 'new-key-canary')))->toBe('sealer_unavailable')
        ->and(DB::table('invoicer_account_secrets')->count())->toBe(0);

    $audit = DB::table('audit_logs')->where('action', 'connector_secret.rejected')->get();
    expect($audit)->toHaveCount(1)
        ->and(json_encode($audit))->toContain('sealer_unavailable')->and(json_encode($audit))->not->toContain('new-key-canary');
});

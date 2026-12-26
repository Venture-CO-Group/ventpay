<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Payments\Infrastructure\Stripe\StripeClient;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Authorization\NotAllowed;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\CredentialUnavailable;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b, P7-P12 (ADR 0014 7., 8.): entering and removing a gateway key.
 *
 * Order: role, then the key's shape and world, then the provider's identity
 * read with the CANDIDATE key — and only then a write, sealed, with the
 * account's source, the audit line and the connection test. Nothing leaves the
 * building here: Http is faked and strays are refused.
 */
/** The reason code a write is refused with, or 'none' when it was not. */
function rejection(callable $write): string
{
    try {
        $write();
    } catch (CredentialRejected $e) {
        return $e->reason;
    }

    return 'none';
}

const CANARY = 'canary7f3a91c2d8';

beforeEach(function () {
    Http::preventStrayRequests();
    Log::spy();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', '');
    config()->set('ventpay.live.payments', false);
    $this->sealer = bind_in_memory_sealer();

    $this->tenant = Tenant::create(['slug' => 'cred-svc', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    app(CurrentActor::class)->bind(AuditActor::member('sso-anna'), ['owner']);

    $this->external = 'acct_1Oq1aB2eZvKYlo2C';
    $this->account = function (bool $live = false, string $source = 'env', ?string $external = null): string {
        $id = (string) Str::uuid();
        DB::table('gateway_accounts')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe', 'external_account_id' => $external ?? $this->external,
            'livemode' => $live, 'credential_source' => $source, 'display_name' => 'Alpha', 'active' => ! $live,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    // One fake, one mutable answer: a second Http::fake() would never be reached (the first stub wins).
    $this->sent = [];
    $this->answer = ['id' => $this->external, 'status' => 200, 'kind' => 'json'];
    Http::fake(function (Request $request) {
        $this->sent[] = $request->url().' '.($request->header('Authorization')[0] ?? '');

        return match ($this->answer['kind']) {
            'exception' => throw new ConnectionException('timed out'),
            'html' => Http::response('<html>', 200),
            default => Http::response($this->answer['status'] === 200 ? ['id' => $this->answer['id'], 'object' => 'account'] : ['error' => ['message' => 'x']], $this->answer['status']),
        };
    });
    $this->stripeAnswers = function (?string $id = null, int $status = 200, string $kind = 'json'): void {
        $this->answer = ['id' => $id ?? $this->external, 'status' => $status, 'kind' => $kind];
    };

    $this->credentials = fn () => app(GatewayCredentials::class);
    $this->reasonText = 'Rotating the key after the quarterly review.';
    $this->replace = fn (string $account, string $key) => ($this->credentials)()->replace($account, 'api_key', new Secret($key), $this->reasonText);
    $this->row = fn (string $account) => DB::table('gateway_account_secrets')->where('account_id', $account)->first();
    $this->audited = fn (string $action) => DB::table('audit_logs')->where('action', $action)->get();
});

it('(P7) only the owner writes — the Domain service asks again, whatever the route said', function () {
    $account = ($this->account)();
    app(CurrentActor::class)->bind(AuditActor::member('sso-bela'), ['admin']);

    expect(fn () => ($this->replace)($account, 'rk_'.'test_ok'))->toThrow(NotAllowed::class)
        ->and(fn () => ($this->credentials)()->remove($account, 'x'))->toThrow(NotAllowed::class)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('(P7) an account of another tenant, or of the other world, does not exist for this write', function () {
    $other = Tenant::create(['slug' => 'cred-other2', 'name' => 'B', 'timezone' => 'Europe/Budapest']);
    $foreign = (string) Str::uuid();
    app(TenantContext::class)->bind($other->id, Mode::Test);
    DB::table('gateway_accounts')->insert([
        'id' => $foreign, 'tenant_id' => $other->id, 'provider' => 'stripe', 'external_account_id' => 'acct_other', 'livemode' => false,
        'credential_source' => 'env', 'display_name' => 'B', 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $liveAccount = ($this->account)(live: true);

    expect(fn () => ($this->replace)($foreign, 'rk_'.'test_ok'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->replace)($liveAccount, 'sk_'.'live_ok'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => ($this->replace)((string) Str::uuid(), 'rk_'.'test_ok'))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('(P7) a change needs a reason', function () {
    $account = ($this->account)();

    expect(fn () => ($this->credentials)()->replace($account, 'api_key', new Secret('rk_'.'test_ok'), '  '))->toThrow(InvalidArgumentException::class)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('(P8) a live key in the test world is refused — live_key_in_test_mode — and nothing is written or asked of the provider', function () {
    $account = ($this->account)();

    try {
        ($this->replace)($account, 'sk_'.'live_'.CANARY);
        $this->fail('expected a refusal');
    } catch (CredentialRejected $e) {
        expect($e->reason)->toBe(CredentialRejected::LIVE_KEY_IN_TEST_MODE)->and($e->getMessage())->not->toContain(CANARY);
    }

    expect(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and($this->sent)->toBe([])
        ->and(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('env');

    $rejected = ($this->audited)('connector_secret.rejected');
    expect($rejected)->toHaveCount(1)
        ->and(json_decode((string) $rejected[0]->changes, true))->toMatchArray(['reason' => 'live_key_in_test_mode', 'slot' => 'api_key']);
});

it('(P8) a key that is not a Stripe secret key at all is refused as invalid_key', function (string $key) {
    $account = ($this->account)();

    expect(rejection(fn () => ($this->replace)($account, $key)))->toBe(CredentialRejected::INVALID_KEY)
        ->and($this->sent)->toBe([]);
})->with(['publishable' => ['pk_'.'test_abc'], 'junk' => ['not a key'], 'truncated' => ['sk_'.'test_']]);

it('(P8) a test key in the live world is refused as wrong_world_key', function () {
    config()->set('ventpay.live.payments', true);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    $account = ($this->account)(live: true);

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_ok')))->toBe(CredentialRejected::WRONG_WORLD_KEY);
});

it('(P9) writing into the live world while PAYMENTS_LIVE is off is refused — live_world_disabled (a 409 on the screen)', function () {
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    $account = ($this->account)(live: true);

    expect(rejection(fn () => ($this->replace)($account, 'sk_'.'live_ok')))->toBe(CredentialRejected::LIVE_WORLD_DISABLED)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and($this->sent)->toBe([]);
});

it('(P10) a key of another Stripe account is refused — account_mismatch — and nothing is written', function () {
    $account = ($this->account)();
    ($this->stripeAnswers)('acct_someone_else');

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_'.CANARY)))->toBe(CredentialRejected::ACCOUNT_MISMATCH)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0)
        ->and(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('env');

    // The candidate key went to the provider, in the header and nowhere else.
    expect($this->sent)->toHaveCount(1)->and($this->sent[0])->toContain('https://api.stripe.com/v1/account');
});

it('(P10) a key the provider turns down is invalid_key; an answer that is not an answer is provider_unverifiable', function (callable $arrange, string $reason) {
    $account = ($this->account)();
    $arrange($this);

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_ok')))->toBe($reason)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
})->with([
    'rejected key (401)' => [fn ($t) => ($t->stripeAnswers)(null, 401), 'invalid_key'],
    'provider 500' => [fn ($t) => ($t->stripeAnswers)(null, 500), 'provider_unverifiable'],
    'rate limited (429)' => [fn ($t) => ($t->stripeAnswers)(null, 429), 'provider_unverifiable'],
    'timeout' => [fn ($t) => ($t->stripeAnswers)(null, 200, 'exception'), 'provider_unverifiable'],
    'not json' => [fn ($t) => ($t->stripeAnswers)(null, 200, 'html'), 'provider_unverifiable'],
]);

it('(P11) a good key is sealed, the account moves to kms, and the connection test runs with the stored key and is recorded', function () {
    $account = ($this->account)();

    $outcome = ($this->replace)($account, 'rk_'.'test_'.CANARY);
    $row = ($this->row)($account);

    expect($outcome->value)->toBe('ok')
        ->and($row->key_mode)->toBe('test')
        ->and($row->set_by_sub)->toBe('sso-anna')
        ->and($row->kid)->toBe('k1')
        ->and($row->sealed)->not->toContain(CANARY)
        ->and(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('kms');

    $test = DB::table('gateway_accounts')->where('id', $account)->first();
    expect($test->last_check_outcome)->toBe('ok')->and($test->last_checked_at)->not->toBeNull();

    // Two calls to /v1/account, both with the candidate key: the identity check, then the connection test.
    expect($this->sent)->toHaveCount(2)
        ->and($this->sent[1])->toBe('https://api.stripe.com/v1/account Bearer rk_test_'.CANARY);
});

it('(P12) the audit line names code, slot, key mode, kid and the previous source — never a value, a hash or a length', function () {
    $account = ($this->account)();
    $key = 'rk_'.'test_'.CANARY;

    ($this->replace)($account, $key);

    $lines = ($this->audited)('connector_secret.replaced');
    expect($lines)->toHaveCount(1);

    $changes = json_decode((string) $lines[0]->changes, true);
    expect(array_keys($changes))->toEqualCanonicalizing(['slot', 'key_mode', 'kid', 'previous_source', 'reason_ref', 'world', 'provider'])
        ->and($changes)->toMatchArray(['slot' => 'api_key', 'key_mode' => 'test', 'kid' => 'k1', 'previous_source' => 'env', 'world' => 'test', 'provider' => 'stripe'])
        ->and(app(Reasons::class)->find($changes['reason_ref']))->toBe($this->reasonText);

    foreach ([$key, CANARY, hash('sha256', $key)] as $needle) {
        expect(json_encode($lines[0]))->not->toContain($needle);
    }

    // Nothing on any other surface: the tables, the log.
    foreach (['audit_logs', 'gateway_accounts', 'gateway_account_secrets', 'reasons', 'idempotency_keys'] as $table) {
        expect(json_encode(DB::table($table)->get()))->not->toContain(CANARY);
    }
    Log::shouldNotHaveReceived('warning');
    Log::shouldNotHaveReceived('error');
});

it('replacing a stored key records the previous source as kms and keeps one row', function () {
    $account = ($this->account)();
    ($this->replace)($account, 'rk_'.'test_first');
    ($this->replace)($account, 'rk_'.'test_second');

    $changes = json_decode((string) ($this->audited)('connector_secret.replaced')->last()->changes, true);
    expect($changes['previous_source'])->toBe('kms')
        ->and(DB::table('gateway_account_secrets')->where('account_id', $account)->count())->toBe(1);
});

it('(P3) with no usable ring the write is refused — sealer_unavailable — before anything is asked of the provider', function () {
    bind_in_memory_sealer(available: false);
    $account = ($this->account)();

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_ok')))->toBe(CredentialRejected::SEALER_UNAVAILABLE)
        ->and($this->sent)->toBe([])
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);
});

it('a provider with no per-tenant credential support is refused — provider_unsupported', function () {
    $account = ($this->account)();
    DB::table('gateway_accounts')->where('id', $account)->update(['provider' => 'simplepay']);

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_ok')))->toBe(CredentialRejected::PROVIDER_UNSUPPORTED);
});

it('removing the key deletes the row and leaves the account without a credential — it does not fall back to the environment key', function () {
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_from_env');
    $account = ($this->account)();
    ($this->replace)($account, 'rk_'.'test_'.CANARY);

    ($this->credentials)()->remove($account, 'The tenant left.');

    expect(($this->row)($account))->toBeNull()
        ->and(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('kms');

    $line = ($this->audited)('connector_secret.removed');
    expect($line)->toHaveCount(1)
        ->and(json_decode((string) $line[0]->changes, true))->toMatchArray(['slot' => 'api_key', 'kid' => 'k1', 'key_mode' => 'test'])
        ->and(json_encode($line[0]))->not->toContain(CANARY);

    expect(fn () => app(StripeClient::class)->get('account', []))
        ->toThrow(CredentialUnavailable::class);
});

it('removing a key that is not there changes nothing and audits nothing', function () {
    $account = ($this->account)();

    ($this->credentials)()->remove($account, 'Tidying up.');

    expect(($this->audited)('connector_secret.removed'))->toHaveCount(0)
        ->and(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('env');
});

it('(P12) a ring that is usable but refuses to seal is refused as sealer_unavailable — and audited as a rejection, without a value', function () {
    $this->sealer->failSeals = true;
    $account = ($this->account)();

    expect(rejection(fn () => ($this->replace)($account, 'rk_'.'test_ok')))->toBe(CredentialRejected::SEALER_UNAVAILABLE)
        ->and(DB::table('gateway_account_secrets')->count())->toBe(0);

    $audit = DB::table('audit_logs')->where('action', 'connector_secret.rejected')->get();
    expect($audit)->toHaveCount(1)
        ->and(json_encode($audit))->toContain('sealer_unavailable')->and(json_encode($audit))->not->toContain('test_ok');
});

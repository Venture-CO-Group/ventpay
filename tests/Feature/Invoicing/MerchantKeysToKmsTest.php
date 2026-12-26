<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBinding;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b (ADR 0014; owner decision 2026-12-26, HUMAN-QUEUE #155 (a) withdrawn): the merchants'
 * agent keys move from the framework Encrypter to the family KMS. Writes go to the KMS only;
 * the old reader stays for one release — it reads the old form when the new one is missing;
 * `ventpay:secrets:migrate-merchant-keys` moves what is left. A key is never printed, audited,
 * or put into an exception.
 */
const MK_KEY = 'merchant-agent-key-canary-71c0e5aa';

function mk_headers(string $tenantId): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.read merchants.write merchants.invoicer.write',
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'mk-'.Str::random(12)];
}

function mk_merchant(string $tenantId, string $ref): string
{
    return (string) test()->withHeaders(mk_headers($tenantId))->postJson('/v1/merchants', [
        'external_ref' => $ref, 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna',
        'tax_number' => '12345678-1-12', 'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');
}

function mk_put(string $tenantId, string $merchantId, ?string $key = MK_KEY)
{
    return test()->withHeaders(mk_headers($tenantId))->putJson("/v1/merchants/{$merchantId}/invoicer", array_filter([
        'api_key' => $key,
        'settings' => ['language' => 'hu', 'send_email' => false],
        'tax_profile' => ['vat_status' => 'subject_exempt'],
    ], static fn ($v) => $v !== null));
}

function mk_row(string $tenantId, string $merchantId): ?object
{
    $context = app(TenantContext::class);
    $context->bind($tenantId, Mode::Test);
    $row = DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchantId)->first();
    $context->forget();

    return $row;
}

/** A row in the OLD form, as the previous release wrote it. */
function mk_legacy_key(string $tenantId, string $merchantId, string $key): void
{
    $context = app(TenantContext::class);
    $context->bind($tenantId, Mode::Test);
    $box = MerchantSecretBox::fromConfig();
    DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchantId)->update([
        'key_sealed' => null, 'key_kid' => null,
        'key_ciphertext' => $box->seal(MerchantSecretBinding::agentKey($tenantId, false, $merchantId), $key),
        'key_id' => $box->keyId(),
    ]);
    $context->forget();
}

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', '');
    $this->sealer = bind_in_memory_sealer();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'mk-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.read', 'merchants.write', 'merchants.invoicer.write'], 'customer_ref_prefix' => 'vemoa']);
    $this->context->forget();
});

it('writes a new key to the KMS columns only — the old columns stay empty', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_1');

    $response = mk_put($this->tenant->id, $id)->assertOk()->assertJsonPath('data.status', 'configured');
    $row = mk_row($this->tenant->id, $id);

    $this->context->bind($this->tenant->id, Mode::Test);
    $configured = DB::table('audit_logs')->where('action', 'merchant_invoicer.configured')->first();
    $this->context->forget();
    expect(json_decode((string) $configured->changes, true)['key_form'])->toBe('kms');

    expect($row->key_sealed)->not->toBeNull()->and($row->key_sealed)->not->toContain(MK_KEY)
        ->and($row->key_kid)->toBe('k1')
        ->and($row->key_ciphertext)->toBeNull()
        ->and($row->key_id)->toBeNull()
        ->and($row->key_hint)->toBe(substr(MK_KEY, -4))
        ->and($response->getContent())->not->toContain(MK_KEY);

    // The binding: the sealed key opens under this row's id and world, and under nothing else.
    $binding = new SecretBinding($this->tenant->id, Mode::Test, 'invoicer', $row->id, 'merchant_agent_key');
    expect($this->sealer->open($row->key_sealed, $binding)->reveal())->toBe(MK_KEY);
});

it('a change that carries no key leaves the stored one alone', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_2');
    mk_put($this->tenant->id, $id);
    $before = mk_row($this->tenant->id, $id)->key_sealed;

    mk_put($this->tenant->id, $id, key: null)->assertOk();

    expect(mk_row($this->tenant->id, $id)->key_sealed)->toBe($before);
});

it('with no usable ring the key is stored in the legacy form, as before M7.8b — and the old reader opens it', function () {
    bind_in_memory_sealer(available: false);
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_3');

    Log::spy();
    mk_put($this->tenant->id, $id)->assertOk()->assertJsonPath('data.status', 'configured');
    $row = mk_row($this->tenant->id, $id);

    // The fallback is loud: a warning that names the merchant, never the key (the ring is the thing to fix).
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'legacy')
        && ! str_contains(json_encode($context), MK_KEY) && ($context['merchant_id'] ?? null) === $id)->once();
    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_invoicer.configured')->latest('created_at')->first();
    $this->context->forget();
    expect(json_decode((string) $audit->changes, true)['key_form'])->toBe('legacy');

    expect($row->key_ciphertext)->toStartWith('vpms1.')->and($row->key_id)->not->toBeNull()
        ->and($row->key_sealed)->toBeNull()->and($row->key_kid)->toBeNull()
        ->and($row->key_hint)->toBe(substr(MK_KEY, -4));

    test()->withHeaders(mk_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk();
});

it('with neither a ring nor the legacy secrets key a key cannot be stored — 409, nothing written', function () {
    bind_in_memory_sealer(available: false);
    config()->set('ventpay.invoicing.merchant.secrets_key', '');
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_3b');

    mk_put($this->tenant->id, $id)->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/invoicer-key-storage-unavailable');

    expect(mk_row($this->tenant->id, $id))->toBeNull();
});

it('a legacy write over a KMS-sealed row replaces it completely: one form only', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_3c');
    mk_put($this->tenant->id, $id);
    expect(mk_row($this->tenant->id, $id)->key_sealed)->not->toBeNull();

    $this->sealer->setAvailable(false);
    mk_put($this->tenant->id, $id, 'second-agent-key-canary-0042')->assertOk();
    $row = mk_row($this->tenant->id, $id);

    expect($row->key_sealed)->toBeNull()->and($row->key_kid)->toBeNull()->and($row->key_ciphertext)->toStartWith('vpms1.');
});

it('a KMS-sealed key copied from another merchant\'s row does not open: the connection test fails closed', function () {
    $a = mk_merchant($this->tenant->id, 'vemoa:mk_swap_a');
    $b = mk_merchant($this->tenant->id, 'vemoa:mk_swap_b');
    mk_put($this->tenant->id, $a);
    mk_put($this->tenant->id, $b, 'other-agent-key-canary-5566');
    $copied = mk_row($this->tenant->id, $a);
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchant_invoicer_accounts')->where('merchant_id', $b)->update(['key_sealed' => $copied->key_sealed, 'key_kid' => $copied->key_kid]);
    $this->context->forget();

    test()->withHeaders(mk_headers($this->tenant->id))->postJson("/v1/merchants/{$b}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'failing')
        ->assertJsonPath('data.last_error_code', 'invoicer_not_configured');
});

it('the connection test reads a KMS-sealed key and an old-form key alike', function () {
    $new = mk_merchant($this->tenant->id, 'vemoa:mk_4');
    $old = mk_merchant($this->tenant->id, 'vemoa:mk_5');
    mk_put($this->tenant->id, $new);
    mk_put($this->tenant->id, $old);
    mk_legacy_key($this->tenant->id, $old, MK_KEY);

    foreach ([$new, $old] as $id) {
        test()->withHeaders(mk_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk();
    }
});

it('migrate moves an old-form key into the KMS columns, keeps the old form for a rollback, audits without a value, and is idempotent', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_6');
    mk_put($this->tenant->id, $id);
    mk_legacy_key($this->tenant->id, $id, MK_KEY);

    expect(Artisan::call('ventpay:secrets:migrate-merchant-keys'))->toBe(0);
    $row = mk_row($this->tenant->id, $id);

    expect($row->key_sealed)->not->toBeNull()->and($row->key_kid)->toBe('k1')
        ->and($row->key_ciphertext)->not->toBeNull()
        ->and(Artisan::output())->not->toContain(MK_KEY);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_invoicer.key_migrated')->get();
    expect($audit)->toHaveCount(1)->and(json_encode($audit))->not->toContain(MK_KEY);

    expect(Artisan::call('ventpay:secrets:migrate-merchant-keys'))->toBe(0)
        ->and(DB::table('audit_logs')->where('action', 'merchant_invoicer.key_migrated')->count())->toBe(1)
        ->and(mk_row($this->tenant->id, $id)->key_sealed)->toBe($row->key_sealed);
});

it('--clear-legacy empties the old form only where the KMS form opens', function () {
    $good = mk_merchant($this->tenant->id, 'vemoa:mk_7');
    mk_put($this->tenant->id, $good);
    mk_legacy_key($this->tenant->id, $good, MK_KEY);
    Artisan::call('ventpay:secrets:migrate-merchant-keys');

    expect(Artisan::call('ventpay:secrets:migrate-merchant-keys', ['--clear-legacy' => true]))->toBe(0);
    $row = mk_row($this->tenant->id, $good);

    expect($row->key_ciphertext)->toBeNull()->and($row->key_id)->toBeNull()->and($row->key_sealed)->not->toBeNull();

    // A row whose KMS form will not open keeps its old form.
    $broken = mk_merchant($this->tenant->id, 'vemoa:mk_8');
    mk_put($this->tenant->id, $broken);
    mk_legacy_key($this->tenant->id, $broken, MK_KEY);
    Artisan::call('ventpay:secrets:migrate-merchant-keys');
    $this->sealer->forget(mk_row($this->tenant->id, $broken)->key_sealed);

    expect(Artisan::call('ventpay:secrets:migrate-merchant-keys', ['--clear-legacy' => true]))->toBe(1)
        ->and(mk_row($this->tenant->id, $broken)->key_ciphertext)->not->toBeNull();
});

it('migrate leaves a key nothing can open exactly as it is, names the merchant, and fails the run', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_9');
    mk_put($this->tenant->id, $id);
    mk_legacy_key($this->tenant->id, $id, MK_KEY);
    $before = mk_row($this->tenant->id, $id)->key_ciphertext;
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));

    expect(Artisan::call('ventpay:secrets:migrate-merchant-keys'))->toBe(1)
        ->and(Artisan::output())->toContain($id)->not->toContain(MK_KEY)
        ->and(mk_row($this->tenant->id, $id)->key_ciphertext)->toBe($before)
        ->and(mk_row($this->tenant->id, $id)->key_sealed)->toBeNull();
});

it('the old rotation and its status see only the old form, never a KMS-sealed row', function () {
    $new = mk_merchant($this->tenant->id, 'vemoa:mk_10');
    mk_put($this->tenant->id, $new);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(app(MerchantInvoicers::class)->keyIdCounts())->toBe([])
        ->and(app(MerchantInvoicers::class)->resealKeys())->toBe(['resealed' => 0, 'unreadable' => 0, 'unreadable_merchant_ids' => []]);
});

it('the KMS column is a registered sealed column with its key id column, bound to the row', function () {
    $column = collect(app(SealedColumns::class)->all())->first(fn ($c) => $c->name() === 'merchant_invoicer_accounts.key_sealed');
    expect($column)->not->toBeNull()->and($column->kidColumn)->toBe('key_kid');

    $row = (object) ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'livemode' => false];
    $binding = $column->bindingFor($row);

    expect($binding->accountId)->toBe($row->id)->and($binding->slot)->toBe('merchant_agent_key')->and($binding->owner)->toBe('invoicer');
});

it('a row must hold at least one form of its key', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_11');
    mk_put($this->tenant->id, $id);
    $this->context->bind($this->tenant->id, Mode::Test);

    expect(fn () => DB::transaction(fn () => DB::table('merchant_invoicer_accounts')->where('merchant_id', $id)->update(['key_sealed' => null, 'key_kid' => null])))
        ->toThrow(QueryException::class, 'one_key_form');
});

it('the merchant PUT keeps a keyed digest of its body in the idempotency store, not a plain hash of the key', function () {
    $id = mk_merchant($this->tenant->id, 'vemoa:mk_idem');
    $hashes = [];

    foreach (['base64:'.base64_encode(str_repeat('a', 32)), 'base64:'.base64_encode(str_repeat('b', 32))] as $appKey) {
        config()->set('app.key', $appKey);
        $key = (string) Str::uuid();
        $headers = mk_headers($this->tenant->id);
        $headers['Idempotency-Key'] = $key;
        test()->withHeaders($headers)->putJson("/v1/merchants/{$id}/invoicer", [
            'api_key' => MK_KEY, 'settings' => ['language' => 'hu', 'send_email' => false], 'tax_profile' => ['vat_status' => 'subject_exempt'],
        ])->assertOk();
        $this->context->bind($this->tenant->id, Mode::Test);
        $hashes[] = DB::table('idempotency_keys')->where('idempotency_key', $key)->value('request_hash');
        $this->context->forget();
    }

    expect($hashes[0])->not->toBeNull()->and($hashes[0])->not->toBe($hashes[1]);
});

<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b, P16 (ADR 0014): the stored-secret tables and the `credential_source` seam.
 */
function schema_tenant(): string
{
    $id = (string) Str::uuid();
    DB::table('tenants')->insert(['id' => $id, 'slug' => 'sch-'.Str::random(6), 'name' => 'Schema', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}

/** The app role is bound by row level security: every write happens as some tenant. */
function as_tenant(string $tenant): void
{
    app(TenantContext::class)->bind($tenant, Mode::Test);
}

function schema_gateway_account(string $tenant, bool $live = false): string
{
    as_tenant($tenant);
    $id = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $id, 'tenant_id' => $tenant, 'provider' => 'stripe', 'external_account_id' => 'acct_sch'.Str::random(6), 'livemode' => $live,
        'credential_source' => 'env', 'display_name' => 'S', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

function schema_secret_row(string $tenant, string $account, array $override = []): array
{
    return $override + [
        'id' => (string) Str::uuid(), 'tenant_id' => $tenant, 'livemode' => false, 'account_id' => $account, 'slot' => 'api_key',
        'sealed' => 'x', 'kid' => 'k1', 'key_mode' => 'test', 'set_by_sub' => 'sso-anna', 'set_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ];
}

it('(P16) gateway_accounts.credential_source now allows env and kms, and nothing else', function () {
    $tenant = schema_tenant();
    $account = schema_gateway_account($tenant);

    DB::table('gateway_accounts')->where('id', $account)->update(['credential_source' => 'kms']);
    expect(DB::table('gateway_accounts')->where('id', $account)->value('credential_source'))->toBe('kms');

    expect(fn () => DB::transaction(fn () => DB::table('gateway_accounts')->where('id', $account)->update(['credential_source' => 'vault'])))
        ->toThrow(QueryException::class, 'credential_source');
});

it('(P16) invoicer_accounts.credential_source: NOT NULL, defaults to env, env or kms only', function () {
    $column = DB::selectOne("select is_nullable, column_default from information_schema.columns where table_name = 'invoicer_accounts' and column_name = 'credential_source'");

    expect($column)->not->toBeNull()
        ->and($column->is_nullable)->toBe('NO')
        ->and($column->column_default)->toContain('env');

    $tenant = schema_tenant();
    as_tenant($tenant);
    $id = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert(['id' => $id, 'tenant_id' => $tenant, 'provider' => 'null', 'active' => true, 'display_name' => 'N', 'created_at' => now(), 'updated_at' => now()]);
    expect(DB::table('invoicer_accounts')->where('id', $id)->value('credential_source'))->toBe('env');

    expect(fn () => DB::transaction(fn () => DB::table('invoicer_accounts')->where('id', $id)->update(['credential_source' => 'vault'])))
        ->toThrow(QueryException::class, 'credential_source');
});

it('(P16) a gateway secret row is one per account and slot, in its own world, and a live key sits only in the live world', function () {
    $tenant = schema_tenant();
    $account = schema_gateway_account($tenant);
    DB::table('gateway_account_secrets')->insert(schema_secret_row($tenant, $account));

    expect(fn () => DB::transaction(fn () => DB::table('gateway_account_secrets')->insert(schema_secret_row($tenant, $account))))
        ->toThrow(QueryException::class, 'unique')
        ->and(fn () => DB::transaction(fn () => DB::table('gateway_account_secrets')->insert(schema_secret_row($tenant, $account, ['slot' => 'webhook_secret']))))
        ->toThrow(QueryException::class, 'slot')
        ->and(fn () => DB::transaction(fn () => DB::table('gateway_account_secrets')->insert(schema_secret_row($tenant, schema_gateway_account($tenant, true), ['key_mode' => 'live']))))
        ->toThrow(QueryException::class, 'key_mode');
});

it('(P16) a secret row cannot point across tenants or across worlds', function () {
    $tenant = schema_tenant();
    $other = schema_tenant();
    $testAccount = schema_gateway_account($tenant);
    as_tenant($other);

    expect(fn () => DB::transaction(fn () => DB::table('gateway_account_secrets')->insert(schema_secret_row($other, $testAccount))))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('gateway_account_secrets')->insert(schema_secret_row($tenant, $testAccount, ['livemode' => true, 'key_mode' => 'live']))))
        ->toThrow(QueryException::class);
});

it('(P16) an invoicer secret row: one per account and slot, agent_key only, in the account\'s world', function () {
    $tenant = schema_tenant();
    as_tenant($tenant);
    $account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert(['id' => $account, 'tenant_id' => $tenant, 'provider' => 'szamlazz', 'active' => true, 'display_name' => 'N', 'created_at' => now(), 'updated_at' => now()]);
    $row = fn (array $o = []) => schema_secret_row($tenant, $account, $o);

    DB::table('invoicer_account_secrets')->insert($row(['slot' => 'agent_key']));

    expect(fn () => DB::transaction(fn () => DB::table('invoicer_account_secrets')->insert($row(['slot' => 'agent_key']))))->toThrow(QueryException::class, 'unique')
        ->and(fn () => DB::transaction(fn () => DB::table('invoicer_account_secrets')->insert($row(['slot' => 'api_key']))))->toThrow(QueryException::class, 'slot')
        ->and(fn () => DB::transaction(fn () => DB::table('invoicer_account_secrets')->insert($row(['slot' => 'agent_key', 'livemode' => true, 'key_mode' => 'live']))))->toThrow(QueryException::class);
});

it('(P16) both tables are registered sealed columns, with their key id column', function () {
    $names = collect(app(SealedColumns::class)->all())->mapWithKeys(fn ($c) => [$c->name() => $c->kidColumn])->all();

    expect($names)->toHaveKey('gateway_account_secrets.sealed')
        ->and($names['gateway_account_secrets.sealed'])->toBe('kid')
        ->and($names)->toHaveKey('invoicer_account_secrets.sealed')
        ->and($names['invoicer_account_secrets.sealed'])->toBe('kid');
});

it('(P16) the registered binding of a row is exactly the one the resolver opens it with', function () {
    $tenant = schema_tenant();
    $account = schema_gateway_account($tenant);
    $row = (object) schema_secret_row($tenant, $account);
    $column = collect(app(SealedColumns::class)->all())->first(fn ($c) => $c->name() === 'gateway_account_secrets.sealed');

    $binding = $column->bindingFor($row);

    expect($binding->tenantId)->toBe($tenant)
        ->and($binding->owner)->toBe('gateway')
        ->and($binding->accountId)->toBe($account)
        ->and($binding->slot)->toBe('api_key')
        ->and($binding->world->value)->toBe('test');
});

it('(P16) the rows sit under forced row level security by tenant — and, like their accounts, in no mode policy: the connector screen lists both worlds', function () {
    foreach (['gateway_account_secrets', 'invoicer_account_secrets'] as $table) {
        $rls = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where relname = ?', [$table]);
        expect($rls->relrowsecurity)->toBeTrue()->and($rls->relforcerowsecurity)->toBeTrue();

        $policies = collect(DB::select('select policyname from pg_policies where tablename = ?', [$table]))->pluck('policyname')->all();
        expect($policies)->toContain('tenant_isolation')->not->toContain('mode_isolation');
    }
});

it('(P16) the stored-secret tables are listed as tenant scoped and as mode attribute tables, like their accounts', function () {
    expect(config('ventpay.tenancy.scoped_tables'))->toContain('gateway_account_secrets')->toContain('invoicer_account_secrets')
        ->and(config('ventpay.tenancy.mode_attribute_tables'))->toContain('gateway_account_secrets')->toContain('invoicer_account_secrets');
});

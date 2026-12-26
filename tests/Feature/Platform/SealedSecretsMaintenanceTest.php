<?php

declare(strict_types=1);

use App\Console\Commands\VentpayRunOwnerMaintenanceCommand;
use App\Modules\Platform\Application\Secrets\RewrapSealedSecrets;
use App\Modules\Platform\Application\Secrets\WalksSealedColumns;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\SealedColumn;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CommitsToDatabase;

uses(CommitsToDatabase::class);

/*
 * M7.8a, P14 (ADR 0014 9.): `ventpay:secrets:rewrap` and `ventpay:secrets:kek-status`.
 *
 * Nothing registers a sealed column until M7.8b, so these tests register a
 * table of their own: `m78_probe_secrets`, under the same tenant policy and
 * FORCE ROW LEVEL SECURITY every real one gets. The commands run on a
 * connection of a NOSUPERUSER role — the shape of the production owner, which
 * FORCE RLS binds (HUMAN-QUEUE #80): a command that does not bind the tenant
 * itself sees an empty table and would report "0 rows" as a clean ring. The
 * test and CI owners are superusers, so only a role like this can prove it.
 */
const PROBE_TABLE = 'm78_probe_secrets';
const PROBE_COLUMN = 'm78_probe_secrets.sealed';
const PROBE_ROLE = 'ventpay_m78_probe';
const PROBE_CONNECTION = 'pgsql_m78_probe';

beforeEach(function () {
    // No skip here: the tests that need no library (the connection guard, the empty registry) run in the zero-credentials job too.
    // A test that seals calls activate_kid(), which skips where there is no library.
    $library = crypto_core_library();
    $this->useCommittedSchema();
    $this->owner = DB::connection('pgsql_owner');

    // The probe role: NOSUPERUSER, and no BYPASSRLS — bound by every policy like the production owner.
    $password = bin2hex(random_bytes(12));
    $this->owner->statement(sprintf('do $$ begin create role %s login nosuperuser nobypassrls; exception when duplicate_object then null; end $$', PROBE_ROLE));
    $this->owner->statement(sprintf("alter role %s password '%s'", PROBE_ROLE, $password));
    config(['database.connections.'.PROBE_CONNECTION => [...config('database.connections.pgsql_owner'), 'username' => PROBE_ROLE, 'password' => $password]]);

    $variable = (string) config('ventpay.tenancy.session_variable');
    $this->owner->statement('drop table if exists '.PROBE_TABLE);
    $this->owner->statement('create table '.PROBE_TABLE.' (
        id uuid primary key,
        tenant_id uuid not null references tenants (id) on delete cascade,
        livemode boolean not null,
        account_id uuid not null,
        slot varchar(32) not null,
        sealed text not null,
        kid varchar(16) not null
    )');
    $this->owner->statement('alter table '.PROBE_TABLE.' enable row level security');
    $this->owner->statement('alter table '.PROBE_TABLE.' force row level security');
    $this->owner->statement('create policy tenant_isolation on '.PROBE_TABLE." using (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid) with check (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)");
    $this->owner->statement('grant select, update on '.PROBE_TABLE.' to '.PROBE_ROLE);
    $this->owner->statement('grant select on tenants to '.PROBE_ROLE);

    // The real columns the modules register (M7.8b) are walked too: the probe role may read them, bound by every policy.
    foreach (app(SealedColumns::class)->all() as $registered) {
        $this->owner->statement(sprintf('grant select, update on %s to %s', $registered->table, PROBE_ROLE));
    }

    config(['ventpay.kms.library' => $library ?? '', 'ventpay.kms.keys' => probe_ring_spec(), 'ventpay.kms.active_kid' => 'k0']);
    app()->forgetInstance(SecretSealer::class);

    app(SealedColumns::class)->register(new SealedColumn(
        table: PROBE_TABLE,
        column: 'sealed',
        binding: fn (object $row): SecretBinding => new SecretBinding(
            (string) $row->tenant_id,
            Mode::fromLivemode((bool) $row->livemode),
            SecretBinding::GATEWAY,
            (string) $row->account_id,
            (string) $row->slot,
        ),
        columns: ['livemode', 'account_id', 'slot'],
        kidColumn: 'kid',
    ));
});

afterEach(function () {
    $this->owner->statement('drop table if exists '.PROBE_TABLE);
    // The probe role is cluster-wide state: it does not outlive the test that made it.
    DB::purge(PROBE_CONNECTION);
    $this->owner->statement(sprintf('drop owned by %s', PROBE_ROLE));
    $this->owner->statement(sprintf('drop role if exists %s', PROBE_ROLE));
    $this->clearCommittedData();
});

function probe_ring_spec(): string
{
    return implode(',', array_map(
        fn (string $kid): string => $kid.':'.base64_encode(hash('sha256', 'ventpay-m78-probe-ring/'.$kid, true)),
        ['k0', 'k1'],
    ));
}

/** Make the ring's active kid the given one, and resolve a fresh sealer. */
function activate_kid(string $kid): SecretSealer
{
    require_crypto_core();
    config(['ventpay.kms.active_kid' => $kid]);
    app()->forgetInstance(SecretSealer::class);

    return app(SecretSealer::class);
}

function probe_tenant(string $slug): string
{
    $id = (string) Str::uuid();
    DB::connection('pgsql_owner')->table('tenants')->insert([
        'id' => $id, 'slug' => $slug.'-'.Str::random(5), 'name' => $slug, 'timezone' => 'Europe/Budapest',
        'default_currency' => 'HUF', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** A row sealed under the sealer's ACTIVE kid. @return array{id: string, plain: string, binding: SecretBinding} */
function probe_row(string $tenant, bool $live, SecretSealer $sealer, string $slot = 'api_key'): array
{
    $id = (string) Str::uuid();
    $account = (string) Str::uuid();
    $plain = 'rk_test_'.Str::random(24);
    $binding = new SecretBinding($tenant, Mode::fromLivemode($live), SecretBinding::GATEWAY, $account, $slot);
    $sealed = $sealer->seal(new Secret($plain), $binding);
    DB::connection('pgsql_owner')->table(PROBE_TABLE)->insert([
        'id' => $id, 'tenant_id' => $tenant, 'livemode' => $live, 'account_id' => $account, 'slot' => $slot,
        'sealed' => $sealed, 'kid' => (string) $sealer->keyIdOf($sealed),
    ]);

    return ['id' => $id, 'plain' => $plain, 'binding' => $binding];
}

function probe_sealed(string $id): string
{
    return (string) DB::connection('pgsql_owner')->table(PROBE_TABLE)->where('id', $id)->value('sealed');
}

function probe_ct(string $sealed): string
{
    return json_decode((string) base64_decode($sealed, true), true)['ct'];
}

it('the probe role really is bound by FORCE RLS: with no tenant bound it sees nothing (the precondition of every test here)', function () {
    $sealer = activate_kid('k0');
    probe_row(probe_tenant('alpha'), false, $sealer);

    expect(DB::connection(PROBE_CONNECTION)->table(PROBE_TABLE)->count())->toBe(0)
        ->and($this->owner->table(PROBE_TABLE)->count())->toBe(1);
});

it('rewrap moves every row of every tenant and both worlds to the active kid, binding the tenant itself', function () {
    $old = activate_kid('k0');
    $alpha = probe_tenant('alpha');
    $beta = probe_tenant('beta');
    $rows = [
        probe_row($alpha, false, $old), probe_row($alpha, true, $old), probe_row($beta, false, $old),
        probe_row($beta, true, $old, 'webhook_key'),
    ];
    $ctBefore = array_map(fn (array $row): string => probe_ct(probe_sealed($row['id'])), $rows);

    $new = activate_kid('k1');
    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain(PROBE_COLUMN.': 4 scanned, 0 already current, 4 rewrapped, 0 changed meanwhile, 0 failed')
        ->assertSuccessful();

    foreach ($rows as $i => $row) {
        $sealed = probe_sealed($row['id']);
        expect($new->keyIdOf($sealed))->toBe('k1')
            ->and($new->open($sealed, $row['binding'])->reveal())->toBe($row['plain'])
            ->and(probe_ct($sealed))->toBe($ctBefore[$i])
            ->and($this->owner->table(PROBE_TABLE)->where('id', $row['id'])->value('kid'))->toBe('k1');
    }
});

it('rewrap is resumable and idempotent: a second run finds nothing to do', function () {
    $old = activate_kid('k0');
    probe_row(probe_tenant('alpha'), false, $old);
    activate_kid('k1');
    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])->assertSuccessful();

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain(PROBE_COLUMN.': 1 scanned, 1 already current, 0 rewrapped, 0 changed meanwhile, 0 failed')
        ->assertSuccessful();
});

it('--dry-run rewraps and verifies in memory but writes nothing, and leaves no audit row', function () {
    $old = activate_kid('k0');
    $row = probe_row($alpha = probe_tenant('alpha'), false, $old);
    $before = probe_sealed($row['id']);
    activate_kid('k1');

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION, '--dry-run' => true])
        ->expectsOutputToContain(PROBE_COLUMN.': 1 scanned, 0 already current, 1 to rewrap, 0 changed meanwhile, 0 failed')
        ->assertSuccessful();

    expect(probe_sealed($row['id']))->toBe($before)
        ->and($this->owner->table('audit_logs')->where('tenant_id', $alpha)->where('action', 'connector_secret.rewrapped')->count())->toBe(0);
});

it('rewrap writes a row only if it is still what it read (optimistic condition): a row changed meanwhile is skipped, the next run takes it', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    $raced = probe_row($tenant, false, $old);
    $quiet = probe_row($tenant, false, $old);
    $real = activate_kid('k1');

    // The sealer a concurrent writer can use: while the command rewraps the raced row, somebody else saves a new secret in it.
    $concurrent = new class($real, $raced) implements SecretSealer
    {
        public function __construct(private SecretSealer $inner, private array $raced) {}

        public function available(): bool
        {
            return $this->inner->available();
        }

        public function unavailableReason(): ?string
        {
            return $this->inner->unavailableReason();
        }

        public function seal(Secret $secret, SecretBinding $binding): string
        {
            return $this->inner->seal($secret, $binding);
        }

        public function open(string $sealed, SecretBinding $binding): Secret
        {
            return $this->inner->open($sealed, $binding);
        }

        public function needsRewrap(string $sealed): bool
        {
            return $this->inner->needsRewrap($sealed);
        }

        public function rewrap(string $sealed, SecretBinding $binding): string
        {
            if ($binding->accountId === $this->raced['binding']->accountId) {
                DB::connection('pgsql_owner')->table(PROBE_TABLE)->where('id', $this->raced['id'])
                    ->update(['sealed' => $this->inner->seal(new Secret('rk_test_saved_meanwhile'), $binding), 'kid' => 'k1']);
            }

            return $this->inner->rewrap($sealed, $binding);
        }

        public function keyIdOf(string $sealed): ?string
        {
            return $this->inner->keyIdOf($sealed);
        }

        public function activeKeyId(): ?string
        {
            return $this->inner->activeKeyId();
        }

        public function keyIds(): array
        {
            return $this->inner->keyIds();
        }
    };
    app()->instance(SecretSealer::class, $concurrent);

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain(PROBE_COLUMN.': 2 scanned, 0 already current, 1 rewrapped, 1 changed meanwhile, 0 failed')
        ->assertSuccessful();

    expect($real->open(probe_sealed($raced['id']), $raced['binding'])->reveal())->toBe('rk_test_saved_meanwhile')
        ->and($real->keyIdOf(probe_sealed($quiet['id'])))->toBe('k1');
});

it('a row that does not open stays on its old kid, is named, fails the run — and the other rows are still moved', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    $good = probe_row($tenant, false, $old);
    $broken = probe_row($tenant, false, $old);
    // Copied under another slot: the sealed text is intact but is not bound to this row.
    $this->owner->table(PROBE_TABLE)->where('id', $broken['id'])->update(['slot' => 'webhook_key']);
    $brokenBefore = probe_sealed($broken['id']);
    $new = activate_kid('k1');
    Log::spy();

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain(PROBE_COLUMN.': 2 scanned, 0 already current, 1 rewrapped, 0 changed meanwhile, 1 failed')
        ->assertFailed();

    expect(probe_sealed($broken['id']))->toBe($brokenBefore)
        ->and($new->keyIdOf(probe_sealed($good['id'])))->toBe('k1');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['row_id'] ?? null) === $broken['id'] && ($context['kid'] ?? null) === 'k0')->once();
});

it('an applied rewrap is audited per tenant and world — counts and kids, never a value', function () {
    $old = activate_kid('k0');
    $alpha = probe_tenant('alpha');
    $row = probe_row($alpha, false, $old);
    probe_row($alpha, false, $old);
    activate_kid('k1');

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])->assertSuccessful();

    $audit = $this->owner->table('audit_logs')->where('tenant_id', $alpha)->where('action', 'connector_secret.rewrapped')->get();
    expect($audit)->toHaveCount(1);
    $changes = json_decode((string) $audit[0]->changes, true);
    expect($audit[0]->livemode)->toBeFalse()
        ->and($audit[0]->actor_type)->toBe('system')
        ->and($changes['to_kid'])->toBe('k1')
        ->and($changes['rewrapped'])->toBe(2)
        ->and($changes['failed'])->toBe(0)
        ->and((string) $audit[0]->changes)->not->toContain($row['plain'])
        ->and((string) $audit[0]->changes)->not->toContain(probe_sealed($row['id']));
});

it('rewrap refuses to run, changing nothing, while the sealer is not available', function () {
    $old = activate_kid('k0');
    $row = probe_row(probe_tenant('alpha'), false, $old);
    $before = probe_sealed($row['id']);
    config(['ventpay.kms.library' => null]);
    app()->forgetInstance(SecretSealer::class);

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('crypto-core library is not loaded')
        ->assertFailed();
    $this->artisan('ventpay:secrets:kek-status', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('crypto-core library is not loaded')
        ->assertFailed();

    expect(probe_sealed($row['id']))->toBe($before);
});

it('succeeds, saying so, while no sealed column is registered (the registry is empty until M7.8b)', function () {
    app()->instance(SealedColumns::class, new SealedColumns);
    activate_kid('k0');

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('no sealed column is registered')->assertSuccessful();
    $this->artisan('ventpay:secrets:kek-status', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('no sealed column is registered')->assertSuccessful();
});

// (The expectations below start with two spaces so they cannot also match the "keep k0: …" line: Mockery hands a line to the first expectation that fits.)
it('kek-status counts rows per kid, binding each tenant, and says which old kid may go', function () {
    $old = activate_kid('k0');
    $alpha = probe_tenant('alpha');
    probe_row($alpha, false, $old);
    probe_row($alpha, true, $old);
    $new = activate_kid('k1');
    probe_row(probe_tenant('beta'), false, $new);

    $this->artisan('ventpay:secrets:kek-status', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('key ring: k0, k1; active: k1')
        ->expectsOutputToContain('  k0: 2 row(s)')
        ->expectsOutputToContain('  k1: 1 row(s)')
        ->expectsOutputToContain('keep k0: 2 row(s) still use it')
        ->assertSuccessful();

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])->assertSuccessful();

    $this->artisan('ventpay:secrets:kek-status', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('  k1: 3 row(s)')
        ->expectsOutputToContain('k0 may be removed from the ring')
        ->assertSuccessful();
});

it('kek-status exits non-zero for a row on a kid outside the ring, and for an envelope that is not well-formed', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    $orphan = probe_row($tenant, false, $old);
    $garbage = probe_row($tenant, false, $old);
    // The ring loses k0 (and gains k2 as the active key): the row still names k0.
    config(['ventpay.kms.keys' => implode(',', array_map(fn (string $kid): string => $kid.':'.base64_encode(hash('sha256', 'ventpay-m78-probe-ring/'.$kid, true)), ['k1', 'k2'])), 'ventpay.kms.active_kid' => 'k2']);
    app()->forgetInstance(SecretSealer::class);
    $this->owner->table(PROBE_TABLE)->where('id', $garbage['id'])->update(['sealed' => 'not-an-envelope', 'kid' => 'k0']);

    $this->artisan('ventpay:secrets:kek-status', ['--connection' => PROBE_CONNECTION])
        ->expectsOutputToContain('1 row(s) on k0, which is not in the key ring')
        ->expectsOutputToContain('1 row(s) hold an envelope that is not well-formed')
        ->assertFailed();

    expect($orphan['id'])->not->toBe($garbage['id']);
});

it('prints no secret, no sealed envelope and no key, on any path', function () {
    $old = activate_kid('k0');
    $row = probe_row(probe_tenant('alpha'), false, $old);
    $sealed = probe_sealed($row['id']);
    activate_kid('k1');

    $output = '';
    foreach (['ventpay:secrets:rewrap', 'ventpay:secrets:kek-status'] as $command) {
        $this->artisan($command, ['--connection' => PROBE_CONNECTION]);
        $output .= Artisan::output();
    }

    expect($output)->not->toContain($row['plain'])->and($output)->not->toContain($sealed)
        ->and($output)->not->toContain(base64_encode(hash('sha256', 'ventpay-m78-probe-ring/k0', true)));
});

it('is not part of the routine owner maintenance, and defaults to the owner connection like the other owner commands', function () {
    $command = Artisan::all()['ventpay:secrets:rewrap'];

    expect(VentpayRunOwnerMaintenanceCommand::DAILY)->not->toContain('ventpay:secrets:rewrap')
        ->and($command->getDefinition()->getOption('connection')->getDefault())->toBe('pgsql_owner')
        ->and(Artisan::all()['ventpay:secrets:kek-status']->getDefinition()->getOption('connection')->getDefault())->toBe('pgsql_owner');
});

/** A sealer that behaves as the inner one, except that rewrap() runs a hook first (to interrupt or race a run). */
function rewrap_hooked_sealer(SecretSealer $inner, Closure $hook): SecretSealer
{
    return new class($inner, $hook) implements SecretSealer
    {
        public function __construct(private SecretSealer $inner, private Closure $hook) {}

        public function available(): bool
        {
            return $this->inner->available();
        }

        public function unavailableReason(): ?string
        {
            return $this->inner->unavailableReason();
        }

        public function seal(Secret $secret, SecretBinding $binding): string
        {
            return $this->inner->seal($secret, $binding);
        }

        public function open(string $sealed, SecretBinding $binding): Secret
        {
            return $this->inner->open($sealed, $binding);
        }

        public function needsRewrap(string $sealed): bool
        {
            return $this->inner->needsRewrap($sealed);
        }

        public function rewrap(string $sealed, SecretBinding $binding): string
        {
            ($this->hook)($binding);

            return $this->inner->rewrap($sealed, $binding);
        }

        public function keyIdOf(string $sealed): ?string
        {
            return $this->inner->keyIdOf($sealed);
        }

        public function activeKeyId(): ?string
        {
            return $this->inner->activeKeyId();
        }

        public function keyIds(): array
        {
            return $this->inner->keyIds();
        }
    };
}

it('refuses to run on the application role: its mode policy hides every row, and "0 rows" would read as a clean ring', function (string $command) {
    // The app role is bound by the RESTRICTIVE mode_isolation policy as well, which the walk (tenant GUC only) does not satisfy:
    // on that connection a count is an empty table. Library-independent: the refusal comes before anything else.
    $role = (string) config('ventpay.tenancy.app_role');
    expect(DB::connection('pgsql')->selectOne('select current_user as u')->u)->toBe($role);

    $this->artisan($command, ['--connection' => 'pgsql'])
        ->expectsOutputToContain('owner connection')
        ->doesntExpectOutputToContain('may be removed')
        ->assertFailed();
})->with(['ventpay:secrets:rewrap', 'ventpay:secrets:kek-status']);

it('an interrupted rewrap still leaves an audit row for the rows it had already moved', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    probe_row($tenant, false, $old);
    probe_row($tenant, false, $old);
    probe_row($tenant, false, $old);
    $real = activate_kid('k1');

    $calls = 0;
    app()->instance(SecretSealer::class, rewrap_hooked_sealer($real, function () use (&$calls): void {
        if (++$calls === 3) {
            throw new RuntimeException('the process was interrupted');
        }
    }));

    expect(fn () => Artisan::call('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION]))->toThrow(RuntimeException::class);

    $audit = $this->owner->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'connector_secret.rewrapped')->get();
    $moved = $this->owner->table(PROBE_TABLE)->where('kid', 'k1')->count();
    expect($moved)->toBe(2)
        ->and($audit->sum(fn (object $row): int => json_decode((string) $row->changes, true)['rewrapped']))->toBe(2);
});

it('audits a rewrap batch by batch, not once at the end', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    foreach (range(1, 3) as $_) {
        probe_row($tenant, false, $old);
    }
    activate_kid('k1');

    $run = new RewrapSealedSecrets(app(SecretSealer::class), app(SealedColumns::class), app(WalksSealedColumns::class), app(TenantContext::class), app(AuditLog::class), batch: 2);
    $run->run(PROBE_CONNECTION);

    $audit = $this->owner->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'connector_secret.rewrapped')->get();
    expect($audit)->toHaveCount(2)
        ->and($audit->sum(fn (object $row): int => json_decode((string) $row->changes, true)['rewrapped']))->toBe(3);
});

it('audits a row it cannot even bind under the row\'s own world, not always the test one', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    $row = probe_row($tenant, true, $old);
    // A slot the binding refuses: the row cannot be bound, so it cannot be opened — and its world is still the live one.
    $this->owner->table(PROBE_TABLE)->where('id', $row['id'])->update(['slot' => 'Bad-Slot']);
    activate_kid('k1');

    $this->artisan('ventpay:secrets:rewrap', ['--connection' => PROBE_CONNECTION])->assertFailed();

    $audit = $this->owner->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'connector_secret.rewrapped')->get();
    expect($audit)->toHaveCount(1)
        ->and($audit[0]->livemode)->toBeTrue()
        ->and(json_decode((string) $audit[0]->changes, true)['failed'])->toBe(1);
});

it('a failing audit between the two worlds of a batch never records the first world twice', function () {
    $old = activate_kid('k0');
    $tenant = probe_tenant('alpha');
    probe_row($tenant, false, $old);
    probe_row($tenant, true, $old);
    $real = activate_kid('k1');

    $real_audit = app(AuditLog::class);
    $failing = new class($real_audit) implements AuditLog
    {
        public int $calls = 0;

        public function __construct(private AuditLog $inner) {}

        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if (++$this->calls === 2) {
                throw new RuntimeException('the audit store is down');
            }

            $this->inner->record($action, $resourceType, $resourceId, $actor, $changes);
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void
        {
            $this->inner->recordChange($action, $resourceType, $resourceId, $actor, $before, $after);
        }
    };

    $run = new RewrapSealedSecrets($real, app(SealedColumns::class), app(WalksSealedColumns::class), app(TenantContext::class), $failing);

    expect(fn () => $run->run(PROBE_CONNECTION))->toThrow(RuntimeException::class, 'the audit store is down');

    // One world was audited (once); the second world's audit is the one that failed — and nothing was recorded again.
    expect($failing->calls)->toBe(2)
        ->and($this->owner->table('audit_logs')->where('tenant_id', $tenant)->where('action', 'connector_secret.rewrapped')->count())->toBe(1);
});

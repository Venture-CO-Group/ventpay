<?php

declare(strict_types=1);

use App\Modules\Identity\Application\ProvisionWorkspaceMember;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Infrastructure\Eloquent\WorkspaceMember;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->provision = app(ProvisionWorkspaceMember::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta GmbH', 'timezone' => 'Europe/Vienna']);
});

function provisioning_identity(string $sub = 'sso-1', array $roles = ['admin']): SsoIdentity
{
    return new SsoIdentity(
        subject: $sub,
        email: 'anna@alpha.test',
        name: 'Anna',
        roles: $roles,
    );
}

it('a bejelentkezés felveszi a tagot a tenantba', function () {
    $member = $this->context->runFor(
        $this->alpha->id,
        fn (): WorkspaceMember => ($this->provision)(provisioning_identity()), Mode::Test
    );

    expect($member->tenant_id)->toBe($this->alpha->id)
        ->and($member->sso_sub)->toBe('sso-1')
        ->and($member->email)->toBe('anna@alpha.test')
        ->and($member->roles)->toBe(['admin'])
        ->and($member->last_seen_at)->not->toBeNull();
});

it('a második bejelentkezés frissít, nem duplikál', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $first = ($this->provision)(provisioning_identity());

    $updated = ($this->provision)(new SsoIdentity(
        subject: 'sso-1',
        email: 'anna.uj@alpha.test',
        name: 'Anna Kovács',
        roles: ['admin', 'finance'],
    ));

    expect(WorkspaceMember::query()->count())->toBe(1)
        ->and($updated->id)->toBe($first->id)
        ->and($updated->email)->toBe('anna.uj@alpha.test')
        ->and($updated->name)->toBe('Anna Kovács')
        ->and($updated->roles)->toBe(['admin', 'finance']);
});

it('ugyanaz az sso_sub két tenantban két külön tag', function () {
    $this->context->runFor($this->alpha->id, fn () => ($this->provision)(provisioning_identity()), Mode::Test);
    $this->context->runFor($this->beta->id, fn () => ($this->provision)(provisioning_identity()), Mode::Test);

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(WorkspaceMember::query()->count())->toBe(1);

    $this->context->bind($this->beta->id, Mode::Test);
    expect(WorkspaceMember::query()->count())->toBe(1);
});

it('ugyanaz az sso_sub egy tenantban csak egyszer szerepelhet', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    ($this->provision)(provisioning_identity());

    expect(fn () => WorkspaceMember::create([
        'sso_sub' => 'sso-1',
        'email' => 'masvalaki@alpha.test',
    ]))->toThrow(QueryException::class);
});

it('tenant kötés nélkül nem vesz fel tagot', function () {
    $this->context->forget();

    expect(fn () => ($this->provision)(provisioning_identity()))
        ->toThrow(TenantContextMissing::class);
});

it('a tag rekordja nem tartalmaz jelszót vagy titkot', function () {
    $columns = array_map(
        fn (object $c): string => (string) $c->column_name,
        DB::select(
            "select column_name from information_schema.columns
             where table_schema = 'public' and table_name = 'workspace_members'"
        )
    );

    foreach ($columns as $column) {
        expect($column)->not->toContain('password')
            ->and($column)->not->toContain('secret')
            ->and($column)->not->toContain('token')
            ->and($column)->not->toBe('ip_address');
    }
});

it('párhuzamos bejelentkezés nem hasal el a unique kényszeren', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    // A verseny vesztese a unique kényszerbe fut; a hívónak ez nem 500, hanem
    // a győztes sora, frissítve.
    WorkspaceMember::create(['sso_sub' => 'sso-race', 'email' => 'elso@alpha.test']);

    $member = ($this->provision)(new SsoIdentity(
        subject: 'sso-race',
        email: 'masodik@alpha.test',
        name: 'Második',
        roles: ['support'],
    ));

    expect(WorkspaceMember::query()->where('sso_sub', 'sso-race')->count())->toBe(1)
        ->and($member->email)->toBe('masodik@alpha.test')
        ->and($member->roles)->toBe(['support']);
});

it('a tag rekordja nem szivárogtat azonosítót JSON-ban', function () {
    $this->context->bind($this->alpha->id, Mode::Test);

    $member = ($this->provision)(provisioning_identity());

    // Egy figyelmetlen response()->json($member) ne szállítson PII-t.
    $serialized = $member->toArray();

    expect($serialized)->not->toHaveKey('sso_sub')
        ->and($serialized)->not->toHaveKey('email');
});

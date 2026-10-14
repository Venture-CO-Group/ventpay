<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * HUMAN-QUEUE #80 review (PR #100): a wizard-rés (1b). Ma egy kivezetett
 * bérlőn `ServiceClients::register()` és `attestCredential()` egyaránt
 * sikerülne — egy ÚJ, aktív service client születne egy olyan bérlőnek,
 * aki már elment, és azon át a `/v1/token-orders` szinkron terhelne
 * (lásd az (c) pontot, `OffboardedTenantBillingTest.php`).
 *
 * A `ProvisionWorkspaceMember`-rel azonos mintát követi: a kivezetés
 * ellenőrzése a doménben, nem csak a route-on.
 *
 * `RebuildsSchemaWithoutTransaction`: a kivezetés jelzőjét csak az OWNER
 * kapcsolat írhatja, és egy másik kapcsolat nem látja a jelen teszt
 * tranzakciójában még el nem köteleződött bérlő-sort.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'sc-off-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $this->clients = app(ServiceClients::class);

    $this->offboard = fn () => DB::connection('pgsql_owner')
        ->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);
});

afterEach(fn () => app(CurrentActor::class)->forget());

function sc_off_as_member(string ...$roles): void
{
    app(CurrentActor::class)->bind(AuditActor::member('sso-person'), $roles);
}

it('kivezetett bérlőn a register() megtagad, és nem ír service_clients sort', function () {
    sc_off_as_member('admin');
    ($this->offboard)();

    expect(fn () => $this->clients->register(
        clientId: 'ventcookie',
        name: 'ventCookie',
        scopes: ['subscriptions.read'],
        customerRefPrefix: 'ventcookie',
        planAllowList: null,
        actor: 'Anna',
    ))->toThrow(TenantOffboarded::class);

    expect(DB::table('service_clients')->where('client_id', 'ventcookie')->exists())->toBeFalse();
});

it('kivezetett bérlőn az attestCredential() megtagad — a kliens pending_ventsso marad', function () {
    sc_off_as_member('admin');
    $this->clients->register('attestme', 'Attest', [], 'attestme', null, 'Anna');

    ($this->offboard)();

    sc_off_as_member('owner');
    expect(fn () => $this->clients->attestCredential('attestme', 'owner-anna'))
        ->toThrow(TenantOffboarded::class);

    expect($this->clients->find('attestme')->credentialStatus)->toBe(CredentialStatus::PendingVentsso)
        ->and(DB::table('audit_logs')->where('action', 'service_client.credential_attested')->count())->toBe(0);
});

it('nem kivezetett bérlőn a register() és az attestCredential() a szokásos módon megy', function () {
    sc_off_as_member('admin');
    $this->clients->register('ok', 'OK', [], 'ok', null, 'Anna');

    sc_off_as_member('owner');
    $this->clients->attestCredential('ok', 'owner-anna');

    expect($this->clients->find('ok')->credentialStatus)->toBe(CredentialStatus::Active);
});

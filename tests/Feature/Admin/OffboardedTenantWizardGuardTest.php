<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;
use Tests\Doubles\AllowsAnyOutboundAddress;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * HUMAN-QUEUE #80 review (PR #100), (1a): az önkiszolgáló integrációs
 * varázsló minden ÍRÁSA — az `abandon` kivételével — ugyanazon őr alá
 * kerül, mint a dunning felülbírálás és a connector-írások.
 *
 * MIÉRT nem az `abandon`: az csak VISSZAVON — deaktiválja a webhook-
 * végpontot, visszavonja a service clientet —, sosem hoz létre vagy
 * aktivál újat. Pontosan az a mintázat, ami miatt a leállítás (`stop`)
 * is nyitva marad (`OffboardedTenantGuardTest.php`).
 *
 * `RebuildsSchemaWithoutTransaction`: a kivezetés jelzőjét csak az OWNER
 * kapcsolat írhatja, és egy másik kapcsolat nem látja a jelen teszt
 * tranzakciójában még el nem köteleződött bérlő-sort.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.live.wizard', true);
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.api.admin_rate_limit_per_minute', 200);
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);

    $this->tenant = Tenant::create(['slug' => 'wiz-off-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (array $roles): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', name: 'Anna', roles: $roles),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->adminSession = ($this->sessionAs)(['admin']);
    $this->ownerSession = ($this->sessionAs)(['owner']);

    $this->post = function (string $path, array $data = [], ?array $session = null) {
        $this->flushHeaders();

        return $this
            ->withSession($session ?? $this->adminSession)
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->post($path, $data);
    };

    $this->postJson = function (string $path, array $data = []) {
        $this->flushHeaders();

        return $this
            ->withSession($this->adminSession)
            ->withHeaders(['Idempotency-Key' => (string) Str::uuid()])
            ->postJson($path, $data);
    };

    $this->get = fn (string $path) => $this->withSession($this->adminSession)->get($path);

    $this->offboard = fn () => DB::connection('pgsql_owner')
        ->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    // Walks a fresh setup up to (and including) `$target`, returning
    // [$id, $expectedVersionAfter, $endpointId|null]. One fresh setup per
    // call — `customer_ref_prefix` is fixed once chosen.
    $this->setupTo = function (string $target) {
        ($this->post)('/admin/integrations', ['app_name' => 'ventWiz', 'customer_ref_prefix' => 'ventwiz']);
        $id = (string) DB::table('integration_setups')->where('customer_ref_prefix', 'ventwiz')->value('id');
        $version = 1;

        if ($target === 'named') {
            return [$id, $version, null];
        }

        ($this->post)("/admin/integrations/{$id}/scopes", [
            'expected_version' => $version, 'scopes' => ['subscriptions.read'], 'plan_allow_list' => null,
        ]);
        $version = 2;

        if ($target === 'scoped') {
            return [$id, $version, null];
        }

        ($this->post)("/admin/integrations/{$id}/client", ['expected_version' => $version, 'client_id' => 'ventwiz']);
        $version = 3;

        if ($target === 'client_registered') {
            return [$id, $version, null];
        }

        ($this->post)("/admin/integrations/{$id}/endpoint", [
            'expected_version' => $version, 'url' => 'https://consumer.test/hooks', 'event_names' => ['subscription.changed'],
        ]);
        $version = 4;
        $endpointId = (string) DB::table('webhook_endpoints')->where('url', 'https://consumer.test/hooks')->value('id');

        if ($target === 'endpoint_registered') {
            return [$id, $version, $endpointId];
        }

        ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => $version]);
        $version = 5;

        if ($target === 'key_revealed') {
            return [$id, $version, $endpointId];
        }

        $secret = app(EndpointSecret::class)->for($endpointId, 1);
        Http::fake(function ($request) use ($secret) {
            $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
            $timestamp = (int) substr($parts[0], 2);
            $given = substr($parts[1], 3);
            $expected = WebhookSignature::sign($timestamp, $request->body(), $secret);

            return hash_equals($expected, $given) ? Http::response('', 200) : Http::response('', 400);
        });

        ($this->post)("/admin/integrations/{$id}/probe", ['expected_version' => $version]);
        $version = 6;

        if ($target === 'tested') {
            return [$id, $version, $endpointId];
        }

        ($this->post)("/admin/integrations/{$id}/awaiting", ['expected_version' => $version]);
        $version = 7;

        if ($target === 'awaiting_ventsso') {
            return [$id, $version, $endpointId];
        }

        throw new RuntimeException("test does not know how to reach '{$target}'");
    };
});

it('kivezetett bérlőn minden pénzmozgató/wizard-írás tagad — az abandon kivételével', function (string $route) {
    [$id, $version] = match ($route) {
        'store' => [null, null],
        'scopes' => ($this->setupTo)('named'),
        'client' => ($this->setupTo)('scoped'),
        'endpoint' => ($this->setupTo)('client_registered'),
        'signing-key' => ($this->setupTo)('endpoint_registered'),
        'probe' => ($this->setupTo)('key_revealed'),
        'awaiting' => ($this->setupTo)('tested'),
        'complete' => ($this->setupTo)('awaiting_ventsso'),
    };

    ($this->offboard)();

    $response = match ($route) {
        'store' => ($this->post)('/admin/integrations', ['app_name' => 'Late', 'customer_ref_prefix' => 'late']),
        'scopes' => ($this->post)("/admin/integrations/{$id}/scopes", [
            'expected_version' => $version, 'scopes' => ['subscriptions.read'], 'plan_allow_list' => null,
        ]),
        'client' => ($this->post)("/admin/integrations/{$id}/client", ['expected_version' => $version, 'client_id' => 'ventwiz']),
        'endpoint' => ($this->post)("/admin/integrations/{$id}/endpoint", [
            'expected_version' => $version, 'url' => 'https://consumer.test/hooks', 'event_names' => ['subscription.changed'],
        ]),
        'signing-key' => ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => $version]),
        'probe' => ($this->post)("/admin/integrations/{$id}/probe", ['expected_version' => $version]),
        'awaiting' => ($this->post)("/admin/integrations/{$id}/awaiting", ['expected_version' => $version]),
        'complete' => ($this->post)("/admin/integrations/{$id}/complete", ['expected_version' => $version], $this->ownerSession),
    };

    $response->assertStatus(409);

    if ($id !== null) {
        // A setup nem lépett tovább.
        expect((int) DB::table('integration_setups')->where('id', $id)->value('version'))->toBe($version);
    } else {
        expect(DB::table('integration_setups')->where('customer_ref_prefix', 'late')->exists())->toBeFalse();
    }
})->with(['store', 'scopes', 'client', 'endpoint', 'signing-key', 'probe', 'awaiting', 'complete']);

/**
 * HUMAN-QUEUE #80 review (PR #100), (1): a konkrét teszt, amit a döntés
 * kért — a `complete` 409-cel tér vissza, és az aktív service client sora
 * sosem keletkezik (a kliens `pending_ventsso` marad).
 */
it('a complete kivezetett bérlőn 409-et ad, és a service client pending_ventsso marad', function () {
    [$id, $version] = ($this->setupTo)('awaiting_ventsso');

    ($this->offboard)();

    ($this->post)("/admin/integrations/{$id}/complete", ['expected_version' => $version], $this->ownerSession)
        ->assertStatus(409);

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('awaiting_ventsso')
        ->and(DB::table('service_clients')->where('client_id', 'ventwiz')->value('credential_status'))->toBe('pending_ventsso');
});

it('kivezetett bérlőn az abandon továbbra is elérhető — csak visszavon, sosem hoz létre', function () {
    [$id, $version] = ($this->setupTo)('scoped');

    ($this->offboard)();

    ($this->post)("/admin/integrations/{$id}/abandon", [
        'expected_version' => $version, 'reason' => 'A bérlő kivezetve, a setup lezárva.',
    ])->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('abandoned');
});

it('nem kivezetett bérlőn a teljes folyamat a szokásos módon ér célba', function () {
    [$id, $version] = ($this->setupTo)('awaiting_ventsso');

    ($this->post)("/admin/integrations/{$id}/complete", ['expected_version' => $version], $this->ownerSession)
        ->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('completed')
        ->and(DB::table('service_clients')->where('client_id', 'ventwiz')->value('credential_status'))->toBe('active');
});

/**
 * HUMAN-QUEUE #80 review (PR #100), SHOULD #3: az `Integrations.vue` és az
 * `IntegrationSetup.vue` saját `tenantOffboarded` propot kap.
 */
it('az /admin/integrations lista és az /admin/integrations/{setup} tenantOffboarded propot kap', function () {
    [$id] = ($this->setupTo)('scoped');

    ($this->get)('/admin/integrations')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', false));

    ($this->get)("/admin/integrations/{$id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', false));

    ($this->offboard)();

    ($this->get)('/admin/integrations')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', true));

    ($this->get)("/admin/integrations/{$id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('tenantOffboarded', true));
});

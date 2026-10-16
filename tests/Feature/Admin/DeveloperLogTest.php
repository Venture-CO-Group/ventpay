<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A fejlesztői képernyő (UI v2, U12): a napló, a kimenő webhookok újraküldése
 * és a gateway-események — és az audit szűrői.
 *
 * A `gateway_events` tábla NINCS bérlőre szűrve; ez a fájl bizonyítja, hogy a
 * képernyő mégsem mutat egy bérlőnek másik bérlő eseményt.
 */
beforeEach(function () {
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.payments.driver', 'stripe');

    $this->tenant = Tenant::create(['slug' => 'dev-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->other = Tenant::create(['slug' => 'dev-beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);

    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->props = fn (string $query, string $role = 'admin'): array => $this->withSession(($this->sessionAs)($role))
        ->get('/admin/developer?'.$query)->assertOk()->viewData('page')['props'];
});

/** Egy gateway-esemény a feldolgozási sorával, a bérlőtől függetlenül. */
function dev_event(string $reference, array $over = [], array $processing = []): string
{
    $id = (string) Str::uuid();
    $at = $over['received_at'] ?? now();

    DB::table('gateway_events')->insert(array_merge([
        'id' => $id, 'provider' => 'stripe', 'external_event_id' => 'evt_'.Str::random(12), 'type' => 'payment_intent.succeeded',
        'payload' => '{"data":{"object":{"id":"'.$reference.'","amount":1500}}}', 'payload_digest' => str_repeat('a', 64),
        'object_reference' => $reference, 'livemode' => false, 'received_at' => $at, 'created_at' => $at,
    ], $over));

    DB::table('gateway_event_processing')->insert(array_merge([
        'gateway_event_id' => $id, 'state' => 'pending', 'attempts' => 0, 'created_at' => $at, 'updated_at' => $at,
    ], $processing));

    return $id;
}

function dev_owner(string $reference, string $tenantId): void
{
    DB::table('gateway_object_owners')->insert([
        'provider' => 'stripe', 'object_reference' => $reference, 'object_kind' => 'payment_intent',
        'tenant_id' => $tenantId, 'created_at' => now(),
    ]);
}

describe('gateway-események', function () {
    it('a bérlő a SAJÁT objektumainak eseményeit látja, másét soha', function () {
        dev_owner('pi_alpha_1', $this->tenant->id);
        dev_owner('pi_beta_1', $this->other->id);

        $mine = dev_event('pi_alpha_1');
        dev_event('pi_beta_1');
        // Senki által nem igényelt objektum: senkié, tehát senkinek nem látszik.
        dev_event('pi_nobody_1');
        // Másik bérlőhöz feloldott esemény, akkor is, ha a mi objektumunkra hivatkozik.
        dev_event('pi_alpha_1', [], ['state' => 'processed', 'processed_at' => now(), 'resolved_tenant_id' => $this->other->id]);

        $items = ($this->props)('tab=events')['items'];

        expect(array_column($items, 'id'))->toBe([$mine]);

        // És fordítva: a másik bérlő is csak a sajátját.
        $theirs = $this->withSession([AdminScope::SESSION_KEY => $this->other->id] + ($this->sessionAs)('admin'))
            ->get('/admin/developer?tab=events')->assertOk()->viewData('page')['props']['items'];

        expect(array_column($theirs, 'objectReference'))->toContain('pi_beta_1')
            ->and(array_column($theirs, 'objectReference'))->not->toContain('pi_alpha_1') // sources disagree: nobody's
            ->and(array_column($theirs, 'objectReference'))->not->toContain('pi_nobody_1');
    });

    it('a megoldott bérlő is elég, és a vitatás a kapcsolódó fizetése révén a miénk', function () {
        dev_owner('pi_alpha_2', $this->tenant->id);

        $resolved = dev_event('pi_unclaimed', [], ['state' => 'processed', 'processed_at' => now(), 'resolved_tenant_id' => $this->tenant->id]);
        $dispute = dev_event('dp_alpha_2', ['related_reference' => 'pi_alpha_2']);

        expect(array_column(($this->props)('tab=events')['items'], 'id'))->toEqualCanonicalizing([$resolved, $dispute]);
    });

    it('csak a kötött világ eseményei látszanak, és a payload redaktált', function () {
        dev_owner('pi_alpha_3', $this->tenant->id);
        dev_event('pi_alpha_3', ['livemode' => true]);
        $test = dev_event('pi_alpha_3', ['payload' => (string) json_encode(['id' => 'pi_alpha_3', 'client_secret' => 'pi_x'.'_secret_'.'zzz', 'card' => ['last4' => '4242'], 'note' => 'ip 203.0.113.9'])]);

        $items = ($this->props)('tab=events')['items'];

        expect(array_column($items, 'id'))->toBe([$test])
            ->and($items[0]['payload'])->not->toContain('zzz')->not->toContain('4242')->not->toContain('203.0.113.9');
    });

    it('a customer.* esemény neve, telefonja, e-mailje és címe sem látszik a nézetben', function () {
        dev_owner('cus_alpha_1', $this->tenant->id);
        dev_owner('prod_alpha_1', $this->tenant->id);
        $customer = dev_event('cus_alpha_1', [
            'type' => 'customer.updated',
            'payload' => (string) json_encode(['data' => ['object' => [
                'id' => 'cus_alpha_1', 'object' => 'customer', 'name' => 'Minta Péter', 'phone' => '+36301234567',
                'description' => 'Minta Kft.', 'metadata' => ['name' => 'Minta Péter'],
                'shipping' => ['name' => 'Minta Péter', 'phone' => '+36301234567'],
                'balance' => 0,
            ]]]),
        ]);
        // Más típusnál a `name` marad: egy termék neve nem személyes adat.
        $product = dev_event('prod_alpha_1', [
            'type' => 'product.updated',
            'payload' => (string) json_encode(['data' => ['object' => ['id' => 'prod_alpha_1', 'name' => 'Pro csomag']]]),
        ]);

        $items = collect(($this->props)('tab=events')['items'])->keyBy('id');

        expect($items[$customer]['payload'])
            ->not->toContain('Minta Péter')->not->toContain('+36301234567')->not->toContain('Minta Kft.')
            ->toContain('"balance": 0')
            ->and($items[$product]['payload'])->toContain('Pro csomag');
    });

    it('a fizetési esemény számlázási adatai, szállítási címe és nyugta-e-mailje sem látszik (security re-review)', function () {
        dev_owner('pi_alpha_9', $this->tenant->id);
        $event = dev_event('pi_alpha_9', [
            'type' => 'charge.succeeded',
            'payload' => (string) json_encode(['data' => ['object' => [
                'id' => 'ch_alpha_9', 'object' => 'charge', 'payment_intent' => 'pi_alpha_9', 'amount' => 3_100_000,
                'billing_details' => ['name' => 'Minta Péter', 'phone' => '+36301234567', 'address' => ['line1' => 'Fő utca 1.']],
                'shipping' => ['name' => 'Minta Péter', 'address' => ['city' => 'Budapest']],
                'receipt_email' => 'peter.minta@example.com',
                'metadata' => ['ventpay_operation' => 'op-1'],
            ]]]),
        ]);

        $payload = collect(($this->props)('tab=events')['items'])->keyBy('id')[$event]['payload'];

        expect($payload)
            ->not->toContain('Minta Péter')->not->toContain('+36301234567')->not->toContain('Fő utca')
            ->not->toContain('Budapest')->not->toContain('peter.minta')
            // Amit a fejlesztő a nyomkövetéshez olvas, megmarad.
            ->toContain('op-1')->toContain('3100000');
    });

    it('a feldolgozási állapot és a „held live” jelzés látszik, a szűrő is működik', function () {
        dev_owner('pi_alpha_4', $this->tenant->id);

        $failed = dev_event('pi_alpha_4', [], ['state' => 'failed', 'failed_at' => now(), 'attempts' => 2]);
        $old = now()->subHours(2);
        $held = dev_event('pi_alpha_4', ['livemode' => true, 'received_at' => $old, 'created_at' => $old], ['created_at' => $old]);
        $fresh = dev_event('pi_alpha_4', ['livemode' => true]);

        $events = app(GatewayEvents::class);

        $live = $events->pageForTenant($this->tenant->id, true);
        $byId = array_column($live->lines, null, 'id');

        expect($byId[$held]->heldLive)->toBeTrue()
            ->and($byId[$fresh]->heldLive)->toBeFalse()
            ->and(array_column($events->pageForTenant($this->tenant->id, true, 'held')->lines, 'id'))->toBe([$held]);

        $test = ($this->props)('tab=events&filter=failed')['items'];

        expect(array_column($test, 'id'))->toBe([$failed])
            ->and($test[0]['state'])->toBe('failed')
            ->and($test[0]['heldLive'])->toBeFalse();
    });

    it('a lapozás kurzorral megy, és egy másik bérlő zaja között is továbbmegy', function () {
        dev_owner('pi_alpha_5', $this->tenant->id);
        dev_owner('pi_beta_5', $this->other->id);

        $ids = [];

        foreach (range(1, 5) as $i) {
            $at = Carbon::parse('2026-10-01 10:00:00')->addMinutes($i * 2);
            $ids[] = dev_event('pi_alpha_5', ['received_at' => $at, 'created_at' => $at]);
            dev_event('pi_beta_5', ['received_at' => $at->copy()->addMinute(), 'created_at' => $at->copy()->addMinute()]);
        }

        $first = ($this->props)('tab=events&limit=2');
        $second = ($this->props)('tab=events&limit=2&cursor='.$first['nextCursor']);
        $third = ($this->props)('tab=events&limit=2&cursor='.$second['nextCursor']);

        $seen = [...array_column($first['items'], 'id'), ...array_column($second['items'], 'id'), ...array_column($third['items'], 'id')];

        expect($seen)->toBe(array_reverse($ids))
            ->and($third['nextCursor'])->toBeNull();
    });

    it('egy hamis kurzor nem kerül lekérdezésbe', function () {
        dev_owner('pi_alpha_6', $this->tenant->id);
        $id = dev_event('pi_alpha_6');

        expect(array_column(($this->props)('tab=events&cursor='.rawurlencode("x'; drop table gateway_events;--"))['items'], 'id'))->toBe([$id]);
    });
});

describe('kimenő webhookok újraküldése', function () {
    beforeEach(function () {
        $this->endpoint = (string) Str::uuid();
        DB::table('webhook_endpoints')->insert([
            'id' => $this->endpoint, 'tenant_id' => $this->tenant->id, 'url' => 'https://hooks.example/venture',
            'event_names' => '["subscription.changed"]', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->delivery = function (string $status = 'dead_lettered', ?string $failure = 'http_500'): string {
            $id = (string) Str::uuid();
            DB::table('webhook_deliveries')->insert([
                'id' => $id, 'tenant_id' => $this->tenant->id, 'endpoint_id' => $this->endpoint, 'event_id' => (string) Str::uuid(),
                'event_name' => 'subscription.changed', 'payload' => '{}', 'status' => $status, 'attempts' => 6,
                'next_attempt_at' => $status === 'pending' ? now() : null,
                'delivered_at' => $status === 'delivered' ? now() : null,
                'dead_lettered_at' => $status === 'dead_lettered' ? now() : null,
                'failure' => $failure, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $id;
        };

        $this->replay = fn (string $id, string $role, ?string $key = null) => $this->withSession(($this->sessionAs)($role))
            ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
            ->post("/admin/developer/deliveries/{$id}/replay");
    });

    it('a lista mutatja a kimenő kézbesítéseket, az újraküldhetőt jelölve', function () {
        $dead = ($this->delivery)();
        ($this->delivery)('delivered', null);
        $stopped = ($this->delivery)('dead_lettered', 'customer_forgotten');

        $items = array_column(($this->props)('tab=deliveries')['items'], null, 'id');

        expect($items)->toHaveCount(3)
            ->and($items[$dead]['replayable'])->toBeTrue()
            ->and($items[$stopped]['replayable'])->toBeFalse()
            ->and(array_column(($this->props)('tab=deliveries&filter=delivered')['items'], 'status'))->toBe(['delivered'])
            ->and(array_keys($items[$dead]))->not->toContain('payload')->not->toContain('url');
    });

    it('a tulajdonos újraküld — a sor visszakerül a sorba, és auditált', function () {
        $id = ($this->delivery)();

        ($this->replay)($id, 'owner')->assertRedirect('/admin/developer?tab=deliveries');

        $row = DB::table('webhook_deliveries')->where('id', $id)->first();

        expect($row->status)->toBe('pending')
            ->and($row->attempts)->toBe(0)
            ->and($row->dead_lettered_at)->toBeNull()
            ->and(DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->where('resource_id', $id)->count())->toBe(1);

        $changes = json_decode((string) DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->value('changes'), true);
        expect(array_keys($changes))->toBe(['event', 'previous_attempts']);
    });

    it('csak a tulajdonos küldhet újra — az admin sem', function (string $role) {
        $id = ($this->delivery)();

        ($this->replay)($id, $role)->assertForbidden();

        expect(DB::table('webhook_deliveries')->where('id', $id)->value('status'))->toBe('dead_lettered')
            ->and(DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->count())->toBe(0);
    })->with(['admin', 'finance', 'support', 'readonly']);

    it('Idempotency-Key nélkül nincs írás', function () {
        $id = ($this->delivery)();

        $this->withSession(($this->sessionAs)('owner'))->post("/admin/developer/deliveries/{$id}/replay")->assertStatus(400);

        expect(DB::table('webhook_deliveries')->where('id', $id)->value('status'))->toBe('dead_lettered');
    });

    it('ugyanazzal a kulccsal ismételve egyszer auditál; új kulccsal már „nem holt levél”, elutasítva', function () {
        $id = ($this->delivery)();
        $key = (string) Str::uuid();

        ($this->replay)($id, 'owner', $key);
        ($this->replay)($id, 'owner', $key);

        expect(DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->count())->toBe(1);

        ($this->replay)($id, 'owner')->assertSessionHasErrorsIn('replay', 'replay');

        expect(DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->count())->toBe(1);
    });

    it('a vevő-szűrő által megállított és a kézbesített sor nem küldhető újra', function () {
        $stopped = ($this->delivery)('dead_lettered', 'customer_ref_prefix_mismatch');
        $delivered = ($this->delivery)('delivered', null);

        foreach ([$stopped, $delivered] as $id) {
            ($this->replay)($id, 'owner')->assertSessionHasErrorsIn('replay', 'replay');
        }

        expect(DB::table('audit_logs')->where('action', 'webhook_delivery.resent')->count())->toBe(0);
    });

    it('másik bérlő kézbesítését nem lehet újraküldeni', function () {
        $this->context->bind($this->other->id, Mode::Test);
        $endpoint = (string) Str::uuid();
        DB::table('webhook_endpoints')->insert([
            'id' => $endpoint, 'tenant_id' => $this->other->id, 'url' => 'https://hooks.example/beta',
            'event_names' => '["subscription.changed"]', 'active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $id = (string) Str::uuid();
        DB::table('webhook_deliveries')->insert([
            'id' => $id, 'tenant_id' => $this->other->id, 'endpoint_id' => $endpoint, 'event_id' => (string) Str::uuid(),
            'event_name' => 'x', 'payload' => '{}', 'status' => 'dead_lettered', 'attempts' => 6,
            'dead_lettered_at' => now(), 'failure' => 'http_500', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->context->bind($this->tenant->id, Mode::Test);

        ($this->replay)($id, 'owner')->assertSessionHasErrorsIn('replay', 'replay');

        $this->context->bind($this->other->id, Mode::Test);
        expect(DB::table('webhook_deliveries')->where('id', $id)->value('status'))->toBe('dead_lettered');
    });
});

describe('az audit szűrői és lapozása', function () {
    beforeEach(function () {
        $this->write = function (string $actor, string $action, string $type, int $minutesAgo = 0): string {
            $id = (string) Str::uuid();
            DB::table('audit_logs')->insert([
                'id' => $id, 'tenant_id' => $this->tenant->id, 'actor_type' => 'member', 'actor_id' => $actor,
                'action' => $action, 'resource_type' => $type, 'resource_id' => (string) Str::uuid(),
                'changes' => null, 'actor_country' => 'HU', 'trace_id' => (string) Str::uuid(), 'created_at' => now()->subMinutes($minutesAgo),
            ]);

            return $id;
        };

        $this->audit = fn (string $query): array => $this->withSession(($this->sessionAs)('admin'))
            ->get('/admin/audit?'.$query)->assertOk()->viewData('page')['props'];
    });

    it('szűr szereplőre, műveletre és erőforrásra — és együtt is', function () {
        $a = ($this->write)('sso-anna', 'customer.updated', 'customer', 3);
        $b = ($this->write)('sso-bela', 'customer.updated', 'customer', 2);
        $c = ($this->write)('sso-anna', 'plan.created', 'plan', 1);

        expect(array_column(($this->audit)('actor=sso-anna')['entries'], 'id'))->toBe([$c, $a])
            ->and(array_column(($this->audit)('action=customer.updated')['entries'], 'id'))->toBe([$b, $a])
            ->and(array_column(($this->audit)('resource=plan')['entries'], 'id'))->toBe([$c])
            ->and(array_column(($this->audit)('actor=sso-anna&action=customer.updated&resource=customer')['entries'], 'id'))->toBe([$a])
            ->and(($this->audit)('actor=sso-anna')['filters'])->toBe(['actor' => 'sso-anna', 'action' => null, 'resource' => null]);
    });

    it('a kurzor a szűrőn belül lapoz, és nem veszít sort', function () {
        $mine = [];

        foreach (range(1, 5) as $i) {
            $mine[] = ($this->write)('sso-anna', 'customer.updated', 'customer', 10 - $i);
            ($this->write)('sso-bela', 'customer.updated', 'customer', 10 - $i);
        }

        $first = ($this->audit)('actor=sso-anna&limit=2');
        $second = ($this->audit)('actor=sso-anna&limit=2&cursor='.$first['nextCursor']);
        $third = ($this->audit)('actor=sso-anna&limit=2&cursor='.$second['nextCursor']);

        expect([...array_column($first['entries'], 'id'), ...array_column($second['entries'], 'id'), ...array_column($third['entries'], 'id')])
            ->toBe(array_reverse($mine))
            ->and($third['nextCursor'])->toBeNull();
    });

    it('egy vezérlőkaraktert tartalmazó szűrő nem szűr', function () {
        ($this->write)('sso-anna', 'customer.updated', 'customer');

        expect(($this->audit)('actor='.rawurlencode("x\x01y"))['filters']['actor'])->toBeNull();
    });
});

it('a fejlesztői képernyő az admin szerepkörtől látszik, az alatta nem', function () {
    $this->withSession(($this->sessionAs)('finance'))->get('/admin/developer')->assertForbidden();
    $this->withSession(($this->sessionAs)('admin'))->get('/admin/developer')->assertOk();
});

it('a fejlesztői napló a kötött bérlő kéréseit mutatja', function () {
    $log = app(ApiRequestLog::class);
    $log->record('req-mine', 'ventsign', 'GET', '/v1/tokens/balance', 200, 7, null, null, '{"balance":1}');

    $this->context->bind($this->other->id, Mode::Test);
    $log->record('req-theirs', 'ventsign', 'GET', '/v1/tokens/balance', 200, 7, null, null, null);
    $this->context->bind($this->tenant->id, Mode::Test);

    $items = ($this->props)('tab=requests')['items'];

    expect(array_column($items, 'requestId'))->toBe(['req-mine'])
        ->and($items[0]['path'])->toBe('/v1/tokens/balance');
});

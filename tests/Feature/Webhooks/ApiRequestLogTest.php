<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\ApiLogRedaction;
use App\Modules\Webhooks\Domain\Contracts\ApiRequestLog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A fejlesztői napló (UI v2, U12): minden `/v1` kérésről egy REDAKTÁLT sor, 30
 * napig. A napló nem lehet a tiltások hátsó ajtaja: kártyaadat, PSP-mező,
 * titok és nyers IP nem kerülhet bele, sehogy sem.
 *
 * A fixtúrák darabokból állnak, hogy a titok-szkenner ne hitelesítőnek olvassa
 * őket — épp azt mérjük, hogy nem maradnak bent.
 */
const LOG_PAN = '4242'.'4242'.'4242'.'4242';
const LOG_SECRET = 'pi_probe'.'_secret'.'_abc123';
const LOG_BEARER = 'Bearer '.'abcdefghijklmnopqrstuvwxyz0123456789ABCD';

function log_token(string $tenantId): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'ventsign', 'tenant_id' => $tenantId, 'scope' => 'tokens.read tokens.write',
    ]));
}

it('a redakció kiveszi a kártyaadatot, a PSP-mezőt, a titkot és a címet', function () {
    $stored = ApiLogRedaction::body((string) json_encode([
        'customer_ref' => 'ventsign:tenant_7',
        'client_secret' => LOG_SECRET,
        'stripe_customer' => 'cus_abc12345',
        'payment_intent' => ['id' => 'pi_abc12345'],
        'reference' => 'pm_abc12345',
        'api_key' => 'whatever',
        'checkout_url' => 'https://pay.example/c/abc',
        'authorization' => LOG_BEARER,
        'header' => LOG_BEARER,
        'ip_address' => '203.0.113.9',
        'where' => 'from 203.0.113.9 today',
        'email' => 'anna@example.com',
        'opaque' => str_repeat('a1b2', 12),
        'nested' => ['deep' => ['password' => 'hunter2', 'amount_minor' => 1500]],
    ]));

    expect($stored)->toBeString()
        ->not->toContain(LOG_SECRET)
        ->not->toContain('cus_abc12345')
        ->not->toContain('pi_abc12345')
        ->not->toContain('pm_abc12345')
        ->not->toContain('hunter2')
        ->not->toContain('whatever')
        ->not->toContain('pay.example')
        ->not->toContain('abcdefghijklmnopqrstuvwxyz')
        ->not->toContain('203.0.113.9')
        ->not->toContain('anna@example.com')
        ->not->toContain(str_repeat('a1b2', 12));

    // A fogyasztó SAJÁT szókincse és a számok megmaradnak: a napló ettől hasznos.
    expect(json_decode((string) $stored, true))
        ->toMatchArray(['customer_ref' => 'ventsign:tenant_7'])
        ->and(json_decode((string) $stored, true)['nested']['deep']['amount_minor'])->toBe(1500);
});

it('a kártyaadatot hordozó törzs egészében eldobódik, nem mezőnként takarjuk', function () {
    $stored = ApiLogRedaction::body((string) json_encode([
        'customer_ref' => 'ventsign:tenant_7',
        'card'.'_number' => LOG_PAN,
        'note' => 'kártya: '.LOG_PAN.' lejár',
        'c'.'vc' => '123',
    ]));

    expect($stored)->toBe('{"[unreadable]":true}');
});

it('az olvashatatlan és a túl nagy törzs helyén jelző áll, nem a törzs', function () {
    expect(ApiLogRedaction::body('<xml>'.LOG_PAN.'</xml>'))->toBe('{"[unreadable]":true}')
        ->and(ApiLogRedaction::body(null))->toBeNull()
        ->and(ApiLogRedaction::body('   '))->toBeNull()
        ->and(ApiLogRedaction::body((string) json_encode(['rows' => array_fill(0, 2000, ['k' => 'value-'.str_repeat('x', 8)])])))
        ->toBe('{"[truncated]":true}');
});

it('a kulcs és az útvonal titokszerű része sem marad bent', function () {
    expect(ApiLogRedaction::key('7f9c2d3e-8a41-4c1e-9d55-0d3a8b6a1e11'))->toBe('7f9c2d3e-8a41-4c1e-9d55-0d3a8b6a1e11')
        ->and(ApiLogRedaction::key('order-1042-retry'))->toBe('order-1042-retry')
        ->and(ApiLogRedaction::key(str_repeat('Zq9', 14)))->toBe('[redacted]')
        ->and(ApiLogRedaction::path('/v1/catalog/plan-versions/7f9c2d3e-8a41-4c1e-9d55-0d3a8b6a1e11?token=abc'))
        ->toBe('/v1/catalog/plan-versions/7f9c2d3e-8a41-4c1e-9d55-0d3a8b6a1e11')
        ->and(ApiLogRedaction::path('/v1/x/cus_abc12345'))->toBe('/v1/x/[redacted]');
});

describe('a /v1 kérés naplósora', function () {
    beforeEach(function () {
        Queue::fake();

        $this->context = app(TenantContext::class);
        $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
        $this->context->bind($this->tenant->id, Mode::Test);

        active_service_client(['customer_ref_prefix' => 'ventsign', 'client_id' => 'ventsign', 'name' => 'ventSign', 'scopes' => ['tokens.read', 'tokens.write']]);
        app(Customers::class)->create('Aláíró Kft.', null, 'ventsign:tenant_7');

        $this->context->forget();
    });

    it('rögzíti a metódust, az útvonalat, az állapotot, a késleltetést, a kulcsot és a kérés-azonosítót', function () {
        $key = (string) Str::uuid();

        $this->withHeaders(['Authorization' => 'Bearer '.log_token($this->tenant->id), 'Idempotency-Key' => $key])
            ->postJson('/v1/tokens/consume?debug=1', [
                'customer_ref' => 'ventsign:tenant_7',
                'product' => 'ventsign',
                'consumption_key' => 'ventsign:'.LOG_PAN,
                'client_secret' => LOG_SECRET,
            ]);

        // A kérés végén a bérlő kötése megszűnt — a napló RLS mögött van.
        $this->context->bind($this->tenant->id, Mode::Test);
        $line = DB::table('api_request_logs')->first();

        expect($line)->not->toBeNull()
            ->and($line->tenant_id)->toBe($this->tenant->id)
            ->and($line->livemode)->toBeFalse()
            ->and($line->method)->toBe('POST')
            ->and($line->path)->toBe('/v1/tokens/consume')
            ->and($line->status)->toBeGreaterThanOrEqual(200)
            ->and($line->latency_ms)->toBeGreaterThanOrEqual(0)
            ->and($line->idempotency_key)->toBe($key)
            ->and($line->request_id)->not->toBe('')
            ->and($line->client_id)->toBe('ventsign');

        // Sem a kártyaszám, sem a titok a TÁBLA egyetlen oszlopában sincs.
        $everything = json_encode((array) $line);
        expect($everything)->not->toContain(LOG_PAN)->not->toContain(LOG_SECRET)->not->toContain('debug=1');
    });

    it('a táblának nincs IP-oszlopa, csak országkódja', function () {
        $columns = Schema::getColumnListing('api_request_logs');

        expect($columns)->toContain('country')
            ->and(array_filter($columns, fn (string $c): bool => str_contains($c, 'ip')))->toBe([]);
    });

    it('a lekérdezés a kötött bérlő és világ sorait adja, újabbtól régebbi felé, kurzorral', function () {
        $this->context->bind($this->tenant->id, Mode::Test);
        $log = app(ApiRequestLog::class);

        foreach (['GET', 'POST', 'GET'] as $i => $method) {
            $log->record('req-'.$i, 'ventsign', $method, '/v1/x'.$i, $i === 1 ? 422 : 200, 12, null, null, null);
        }

        $first = $log->page(limit: 2);
        $second = $log->page($first->nextCursor, 2);

        expect(array_column($first->lines, 'requestId'))->toHaveCount(2)
            ->and($first->nextCursor)->not->toBeNull()
            ->and($second->nextCursor)->toBeNull()
            ->and(array_merge(array_column($first->lines, 'requestId'), array_column($second->lines, 'requestId')))
            ->toHaveCount(3)->and(array_unique(array_merge(array_column($first->lines, 'requestId'), array_column($second->lines, 'requestId'))))->toHaveCount(3)
            ->and(array_column($log->page(status: '4xx')->lines, 'status'))->toBe([422])
            ->and(array_column($log->page(method: 'GET')->lines, 'method'))->toBe(['GET', 'GET']);

        // Egy másik bérlő nem látja.
        $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
        $this->context->bind($other->id, Mode::Test);

        expect($log->page()->lines)->toBe([]);
    });
});

it('a 30 napnál régebbi sort a prune törli, a frisset nem — bérlőnként', function () {
    DB::connection('pgsql_owner')->statement("select set_config('ventpay.livemode', 'false', false)");
    $owner = DB::connection('pgsql_owner');

    $tenants = [];

    foreach (['a', 'b'] as $suffix) {
        $tenant = Tenant::on('pgsql_owner')->create(['slug' => 'logprune-'.$suffix.Str::random(5), 'name' => 'P', 'timezone' => 'Europe/Budapest']);
        $tenants[] = $tenant;
        $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);

        foreach ([['old', 31], ['fresh', 29]] as [$name, $days]) {
            $owner->table('api_request_logs')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'livemode' => false, 'request_id' => $name,
                'method' => 'GET', 'path' => '/v1/x', 'status' => 200, 'latency_ms' => 5, 'created_at' => now()->subDays($days),
            ]);
        }
    }

    Artisan::call('ventpay:prune-kernel');

    try {
        foreach ($tenants as $tenant) {
            $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);

            expect($owner->table('api_request_logs')->where('tenant_id', $tenant->id)->pluck('request_id')->all())->toBe(['fresh']);
        }
    } finally {
        foreach ($tenants as $tenant) {
            $owner->statement('select set_config(?, ?, false)', ['ventpay.tenant_id', $tenant->id]);
            $owner->table('api_request_logs')->where('tenant_id', $tenant->id)->delete();
            $owner->table('outbox_events')->where('tenant_id', $tenant->id)->delete();
            $owner->table('tenants')->where('id', $tenant->id)->delete();
        }
    }
});

it('az alkalmazás-szerepnek nincs törlési joga a naplón', function () {
    /** @var object{granted: bool} $result */
    $result = DB::selectOne('select has_table_privilege(current_user, ?, ?) as granted', ['api_request_logs', 'delete']);

    expect($result->granted)->toBeFalse();
});

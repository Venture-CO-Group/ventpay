<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Http\Middleware\RequireIdempotencyKey;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    // A counter, so a repeat that actually ran the handler twice is visible.
    $this->runs = new class
    {
        public int $count = 0;
    };

    Route::middleware(['idempotency'])->group(function (): void {
        Route::post('/_test/charges', fn () => response()->json([
            'id' => 'charge_1',
            'runs' => ++$this->runs->count,
        ], 201));

        Route::post('/_test/refunds', fn () => response()->json(['id' => 'refund_1'], 201));

        // Minden állapotváltoztató metódus ugyanazon a kapun megy át.
        Route::match(['patch', 'put', 'delete'], '/_test/charges', fn () => response()->json(['ok' => true]));

        Route::post('/_test/failing', fn () => response()->json(['error' => 'nope'], 422));

        Route::post('/_test/exploding', function (): void {
            throw new RuntimeException('the provider is down');
        });

        Route::get('/_test/charges', fn () => response()->json(['ok' => true]));
    });
});

/**
 * @param  array<string, mixed>  $body
 */
function charge(array $body = ['amount_minor' => 1000], ?string $key = null, string $uri = '/_test/charges'): TestResponse
{
    return test()->postJson($uri, $body, array_filter(['Idempotency-Key' => $key]));
}

it('idempotencia-kulcs nélkül 400, RFC 7807 alakban', function (string $method) {
    $response = test()->json($method, '/_test/charges', ['amount_minor' => 1000]);

    $response->assertStatus(400)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('title', 'Idempotency-Key required')
        ->assertJsonStructure(['type', 'title', 'status', 'detail', 'trace_id']);
})->with(['post', 'patch', 'put', 'delete']);

it('a GET nem kér idempotencia-kulcsot', function () {
    test()->getJson('/_test/charges')->assertOk()->assertJson(['ok' => true]);
});

it('ugyanaz a kulcs kétszer: a második válasz bitre azonos', function () {
    $key = (string) Str::uuid();

    $first = charge(key: $key)->assertStatus(201);
    $second = charge(key: $key)->assertStatus(201);

    expect($second->getContent())->toBe($first->getContent())
        ->and($second->headers->get('Idempotent-Replay'))->toBe('true')
        ->and($first->headers->get('Idempotent-Replay'))->toBeNull();
});

it('a kezelő csak egyszer fut le', function () {
    $key = (string) Str::uuid();

    charge(key: $key);
    charge(key: $key);
    charge(key: $key);

    expect($this->runs->count)->toBe(1);
});

it('ugyanaz a kulcs eltérő body-val 422, nem néma felülírás', function () {
    $key = (string) Str::uuid();

    charge(['amount_minor' => 1000], $key)->assertStatus(201);

    charge(['amount_minor' => 9999], $key)
        ->assertStatus(422)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('title', 'Idempotency-Key reused with a different request');
});

it('ugyanaz a kulcs másik végponton konfliktus, nem második művelet', function () {
    // Egy kulcs egy művelet. Végpontonként külön kulcstér azt engedné meg,
    // hogy ugyanaz a kulcs egy terhelést és egy visszatérítést is lefuttasson,
    // és a hívó, aki a kulcsban bízott, mindkettőt megkapja.
    $key = (string) Str::uuid();

    charge(key: $key, uri: '/_test/charges')->assertStatus(201);
    charge(key: $key, uri: '/_test/refunds')->assertStatus(422);
});

it('a kulcs tenantonként külön él', function () {
    $key = (string) Str::uuid();
    charge(key: $key)->assertStatus(201);

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta GmbH', 'timezone' => 'Europe/Vienna',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    // Ugyanaz a kulcs, másik tenant: új művelet, nem visszajátszás.
    charge(key: $key)->assertStatus(201)->assertHeaderMissing('Idempotent-Replay');
});

it('párhuzamos azonos kulcsú kérés 409, és nem fut le kétszer', function () {
    $key = (string) Str::uuid();

    // Egy valódi kérés hozza létre a sort — így a lenyomat pontosan az, amit a
    // middleware számol, nem a tesztben újraírt formula.
    charge(key: $key)->assertStatus(201);

    // Aztán úgy állítjuk be, mintha még futna: a zár él, válasz nincs.
    DB::table('idempotency_keys')->where('idempotency_key', $key)->update([
        'response_status' => null,
        'response_body' => null,
        'completed_at' => null,
        'locked_until' => now()->addMinutes(5),
    ]);

    charge(key: $key)
        ->assertStatus(409)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('title', 'Operation already in progress');

    // A kezelő egyszer futott: a második kérés nem indított másodikat.
    expect($this->runs->count)->toBe(1);
});

it('a lejárt kulcs újrahasználható', function () {
    $key = (string) Str::uuid();

    charge(key: $key)->assertStatus(201);

    DB::table('idempotency_keys')
        ->where('idempotency_key', $key)
        ->update(['expires_at' => now()->subMinute()]);

    charge(key: $key)->assertStatus(201)->assertHeaderMissing('Idempotent-Replay');

    expect($this->runs->count)->toBe(2)
        // Újrahasználat: a sor felülíródik, nem duplikálódik.
        ->and(DB::table('idempotency_keys')->where('idempotency_key', $key)->count())->toBe(1);
});

it('a kliens hibáját nem rögzíti, tehát a művelet újrapróbálható', function () {
    // Egy 4xx jöhet a szolgáltatói terhelés *után* is (autorizáció,
    // deviza-ütközés). Memoizálva 24 órán belül semmilyen újrapróbálás nem
    // futtatná le a műveletet.
    $key = (string) Str::uuid();

    charge(key: $key, uri: '/_test/failing')->assertStatus(422);
    charge(key: $key, uri: '/_test/failing')
        ->assertStatus(422)
        ->assertHeaderMissing('Idempotent-Replay');
});

it('a szerverhibát nem rögzíti, tehát újrapróbálható', function () {
    $key = (string) Str::uuid();

    // A hívó nem tudja, lefutott-e a művelet; egy 500-as választ visszajátszani
    // annyi lenne, mint elzárni az újrapróbálkozás útját.
    charge(key: $key, uri: '/_test/exploding')->assertStatus(500);

    expect(DB::table('idempotency_keys')->where('idempotency_key', $key)->value('completed_at'))
        ->toBeNull();
});

it('a válasz a DB-ben él, nem csak a cache-ben', function () {
    $key = (string) Str::uuid();

    charge(key: $key)->assertStatus(201);

    /** @var object{response_status: int, response_body: string, completed_at: string} $row */
    $row = DB::table('idempotency_keys')->where('idempotency_key', $key)->first();

    expect((int) $row->response_status)->toBe(201)
        ->and($row->completed_at)->not->toBeNull()
        ->and((string) $row->response_body)->toContain('charge_1');
});

it('tenant kötés nélkül nem tárol kulcsot', function () {
    $this->context->forget();

    // A kulcs tenantonként egyedi; kötés nélkül nincs hová tenni.
    charge(key: (string) Str::uuid())->assertStatus(400);
});

it('az 500-as választ sem rögzíti, nem csak a kivételt', function () {
    Route::middleware(['idempotency'])->post('/_test/broken', fn () => response()->json(['error' => 'x'], 500));

    $key = (string) Str::uuid();

    charge(key: $key, uri: '/_test/broken')->assertStatus(500);

    expect(DB::table('idempotency_keys')->where('idempotency_key', $key)->value('completed_at'))
        ->toBeNull();

    // Újrapróbálható: a kulcs nem maradt lezárva.
    charge(key: $key, uri: '/_test/broken')->assertStatus(500);
});

it('a versenyt a DB dönti el, és nem mérgezi meg a tranzakciót', function () {
    // Egy unique violation megmérgezi a körülvevő PostgreSQL tranzakciót
    // (SQLSTATE 25P02): utána minden utasítás elhasal, tehát az a művelet, ami
    // épp a versenyt hivatott kezelni, nem tudna felállni belőle. Ezért a
    // claim `on conflict do nothing`, nem insert-és-kivételt-kapni.
    $key = (string) Str::uuid();
    $endpoint = 'POST /_test/charges';
    $hash = hash('sha256', (string) json_encode(['amount_minor' => 1000]));

    charge(key: $key)->assertStatus(201);

    DB::transaction(function () use ($key, $endpoint, $hash): void {
        $record = app(IdempotencyStore::class)->claim($key, $endpoint, $hash);

        expect($record)->not->toBeNull()
            ->and($record->isComplete())->toBeTrue();

        // A tranzakció még él: egy megmérgezett tranzakcióban ez 25P02-vel halna.
        expect(DB::table('audit_logs')->count())->toBe(0);
    });

    expect($this->runs->count)->toBe(1);
});

it('ismeretlen idempotencia-mód programozói hiba, és hangosan elszáll', function () {
    // NIT (packet 2 review): a middleware paraméterének csak a route
    // definíciója a hívója — egy elgépelt `idempotency:no-stor` nem
    // olvadhat bele a szokásos, memoizáló viselkedésbe némán.
    expect(fn () => (new RequireIdempotencyKey(
        app(IdempotencyStore::class),
        $this->context,
        app(CurrentActor::class),
    ))->handle(request(), fn () => response(), 'no-stor'))
        ->toThrow(InvalidArgumentException::class);
});

it('a kulcs a hívóé: ugyanazon a bérlőn egy MÁSIK hívó a pontos kulccsal és törzzsel sem kapja meg az első választ (HUMAN-QUEUE #157)', function () {
    $actors = app(CurrentActor::class);
    $key = (string) Str::uuid();

    $actors->bind(AuditActor::serviceClient('client-a'));
    $first = charge(key: $key)->assertStatus(201);

    // Ugyanaz a hívó: visszajátszás, a kezelő nem fut újra.
    charge(key: $key)->assertStatus(201)->assertHeader('Idempotent-Replay', 'true');

    // Másik service client, és egy ember ugyanazon a bérlőn: nem kapja meg A válaszát,
    // és a kezelő sem fut le a kulccsal.
    $actors->bind(AuditActor::serviceClient('client-b'));
    $other = charge(key: $key)->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');
    expect($other->getContent())->not->toContain('charge_1');

    $actors->bind(AuditActor::member('sso-subject-1'));
    charge(key: $key)->assertStatus(422);

    $actors->forget();
    charge(key: $key)->assertStatus(422);

    expect($this->runs->count)->toBe(1)
        ->and($first->json('runs'))->toBe(1);
});

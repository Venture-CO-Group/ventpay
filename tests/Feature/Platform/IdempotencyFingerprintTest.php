<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\IdempotencyStore;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->runs = new class
    {
        public int $count = 0;

        /** @var list<string> */
        public array $seen = [];
    };

    Route::middleware(['idempotency'])->group(function (): void {
        Route::post('/_test/subs/{subscription}/cancel', function (string $subscription) {
            $this->runs->count++;
            $this->runs->seen[] = $subscription;

            return response()->json(['canceled' => $subscription], 201);
        })->name('test.subscriptions.cancel');

        Route::post('/_test/charges', function () {
            $this->runs->count++;

            return response()->json([
                'runs' => $this->runs->count,
                'dry' => (string) request()->query('dry_run'),
            ], 201);
        });

        Route::post('/_test/attachments', function () {
            $this->runs->count++;

            return response()->json([
                'stored' => request()->file('document')?->getClientOriginalName(),
            ], 201);
        });
    });
});

it('a százalékkódolt útvonal ugyanaz a művelet, nem egy második', function () {
    // A nyers path a dekódolás előtti alak: /sub_1 és /sub%5F1 két külön
    // "endpoint" lenne, és a kulcs megkerülhető — egy cancel végponton ez
    // dupla művelet.
    $key = (string) Str::uuid();

    $first = test()->postJson('/_test/subs/sub_1/cancel', [], ['Idempotency-Key' => $key]);
    $second = test()->postJson('/_test/subs/sub%5F1/cancel', [], ['Idempotency-Key' => $key]);

    $first->assertStatus(201);
    $second->assertStatus(201)->assertHeader('Idempotent-Replay', 'true');

    expect($this->runs->count)->toBe(1)
        ->and($second->getContent())->toBe($first->getContent());
});

it('más útvonal-paraméter ugyanazzal a kulccsal konfliktus', function () {
    $key = (string) Str::uuid();

    test()->postJson('/_test/subs/sub_1/cancel', [], ['Idempotency-Key' => $key])->assertStatus(201);

    // Egy kulcs egy műveletet jelent. Másik előfizetésre ugyanazzal a kulccsal
    // nem egy második lemondás jár, hanem konfliktus.
    test()->postJson('/_test/subs/sub_2/cancel', [], ['Idempotency-Key' => $key])
        ->assertStatus(422);

    expect($this->runs->seen)->toBe(['sub_1']);
});

it('a query string a lenyomat része', function () {
    // ?dry_run=1 és ?dry_run=0 nem ugyanaz a kérés. A régi lenyomat egyiket sem
    // látta, tehát a második a *másik* művelet válaszát kapta vissza.
    $key = (string) Str::uuid();

    test()->postJson('/_test/charges?dry_run=1', [], ['Idempotency-Key' => $key])->assertStatus(201);

    test()->postJson('/_test/charges?dry_run=0', [], ['Idempotency-Key' => $key])
        ->assertStatus(422);
});

it('a query paraméterek sorrendje nem tesz különbséget', function () {
    $key = (string) Str::uuid();

    test()->postJson('/_test/charges?a=1&b=2', [], ['Idempotency-Key' => $key])->assertStatus(201);

    test()->postJson('/_test/charges?b=2&a=1', [], ['Idempotency-Key' => $key])
        ->assertStatus(201)
        ->assertHeader('Idempotent-Replay', 'true');
});

it('multipart kérésnél a fájl tartalma is a lenyomat része', function () {
    // A php://input multipartnál nem olvasható, tehát a nyers törzs üres: a
    // lenyomat minden feltöltésre az üres string hash-e volt, és a második,
    // más fájllal jövő kérés az elsőt kapta vissza — a fájl csendben elveszett.
    $key = (string) Str::uuid();

    test()->post(
        '/_test/attachments',
        ['document' => UploadedFile::fake()->createWithContent('invoice-A.pdf', 'A tartalom')],
        ['Idempotency-Key' => $key]
    )->assertStatus(201);

    test()->post(
        '/_test/attachments',
        ['document' => UploadedFile::fake()->createWithContent('invoice-B.pdf', 'B tartalom')],
        ['Idempotency-Key' => $key]
    )->assertStatus(422);

    expect($this->runs->count)->toBe(1);
});

it('ugyanaz a multipart fájl visszajátszás', function () {
    $key = (string) Str::uuid();

    $first = test()->post(
        '/_test/attachments',
        ['document' => UploadedFile::fake()->createWithContent('invoice-A.pdf', 'A tartalom')],
        ['Idempotency-Key' => $key]
    )->assertStatus(201);

    test()->post(
        '/_test/attachments',
        ['document' => UploadedFile::fake()->createWithContent('invoice-A.pdf', 'A tartalom')],
        ['Idempotency-Key' => $key]
    )->assertStatus(201)->assertHeader('Idempotent-Replay', 'true');

    expect($first->getContent())->toContain('invoice-A.pdf');
});

it('a tárolt művelet a végpontra és a tenantra van kötve', function () {
    // A mutáns, amit a review talált: a complete() endpoint-szűrője nélkül a
    // charge újrapróbálása a refund válaszát kapná — a kliens azt hinné, a
    // terhelés lefutott.
    $store = app(IdempotencyStore::class);
    $key = (string) Str::uuid();
    $hash = hash('sha256', 'body');

    $store->claim($key, 'POST /_test/charges', $hash);
    $store->complete($key, $hash, 201, '{"id":"charge_1"}');

    // Ugyanaz a kulcs, másik művelet: a lenyomat nem egyezik, tehát a hívó nem
    // a visszatérítés válaszát kapja a terhelés újrapróbálásakor.
    $charge = $store->claim($key, 'POST /_test/charges', $hash);
    $refund = $store->claim($key, 'POST /_test/refunds', hash('sha256', 'other'));

    expect($charge?->responseBody)->toBe('{"id":"charge_1"}')
        ->and($refund?->requestHash)->not->toBe(hash('sha256', 'other'));
});

it('a tárolt válasz fejlécei is visszajönnek', function () {
    Route::middleware(['idempotency'])->post('/_test/created', fn () => response()
        ->json(['id' => 'thing_1'], 201)
        ->header('Location', 'https://ventpay.app/v1/things/thing_1'));

    $key = (string) Str::uuid();

    test()->postJson('/_test/created', [], ['Idempotency-Key' => $key])->assertStatus(201);

    test()->postJson('/_test/created', [], ['Idempotency-Key' => $key])
        ->assertStatus(201)
        ->assertHeader('Idempotent-Replay', 'true')
        ->assertHeader('Location', 'https://ventpay.app/v1/things/thing_1');
});

it('a 4xx nem rögzül, tehát a művelet újrapróbálható', function () {
    // Egy kivételből rendert 4xx (autorizáció, deviza-ütközés) azután is jöhet,
    // hogy a PSP-nél a művelet már lement. Ha ezt memoizáljuk, 24 órán belül
    // semmilyen újrapróbálás nem tudja lefuttatni a műveletet.
    Route::middleware(['idempotency'])->post('/_test/rejected', function () {
        $this->runs->count++;

        return response()->json(['error' => 'nope'], 422);
    });

    $key = (string) Str::uuid();

    test()->postJson('/_test/rejected', [], ['Idempotency-Key' => $key])->assertStatus(422);
    test()->postJson('/_test/rejected', [], ['Idempotency-Key' => $key])->assertStatus(422);

    expect($this->runs->count)->toBe(2)
        ->and(DB::table('idempotency_keys')->where('idempotency_key', $key)->value('completed_at'))
        ->toBeNull();
});

it('a félúton meghalt kérés zárja rövid életű, nem napos', function () {
    $key = (string) Str::uuid();
    $endpoint = 'POST /_test/charges';

    app(IdempotencyStore::class)->claim($key, $endpoint, hash('sha256', 'body'));

    // A zár lejár percek alatt; a válasz visszajátszása 24 óráig él. Egy
    // folyamat, ami a claim és a complete között meghalt, nem fagyaszthatja be
    // a műveletet egy napra.
    DB::table('idempotency_keys')
        ->where('idempotency_key', $key)
        ->update(['locked_until' => now()->subHour()]);

    $record = app(IdempotencyStore::class)->claim($key, $endpoint, hash('sha256', 'body'));

    expect($record)->toBeNull();
});

it('a lejárt zárú claim átvétele után a késő első válasz NEM kerül az átvevő lenyomata alá, és az első kérés nem engedi el az átvevő claimjét (#157 review S1)', function () {
    $store = app(IdempotencyStore::class);
    $key = (string) Str::uuid();
    $first = hash('sha256', 'first caller');
    $second = hash('sha256', 'second caller');

    expect($store->claim($key, 'POST /_test/charges', $first))->toBeNull();

    // Az első kérés tovább fut, mint a zár: a második átveszi a kulcsot.
    DB::table('idempotency_keys')->where('idempotency_key', $key)->update(['locked_until' => now()->subSecond()]);
    expect($store->claim($key, 'POST /_test/charges', $second))->toBeNull();

    // Az első kérés most végez: a válasza nem íródik a második claim alá…
    $store->complete($key, $first, 201, '{"id":"first_answer"}');
    // …és a hibaágán sem engedi el a még futó második claimet.
    $store->release($key, $first);

    $record = $store->claim($key, 'POST /_test/charges', $second);

    expect($record)->not->toBeNull()
        ->and($record?->isComplete())->toBeFalse()
        ->and($record?->responseBody)->toBeNull()
        ->and($record?->requestHash)->toBe($second);
});

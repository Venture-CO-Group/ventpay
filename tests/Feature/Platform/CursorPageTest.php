<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Http\CursorPage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    // Ten audit rows: an append-only table is a fair stand-in for the payment
    // lists this will page through from M1 on.
    foreach (range(1, 10) as $index) {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'actor_type' => 'system',
            'action' => 'thing.happened',
            'resource_type' => 'thing',
            'resource_id' => str_pad((string) $index, 3, '0', STR_PAD_LEFT),
            'created_at' => now(),
        ]);
    }
});

function audit_page(?string $cursor = null, int $limit = 3): CursorPage
{
    return CursorPage::from(
        DB::table('audit_logs')->select(['resource_id', 'id']),
        $cursor,
        $limit,
        'resource_id',
    );
}

it('az első oldal a limitnyi elemet adja, és jelzi a következőt', function () {
    $page = audit_page();

    expect($page->items)->toHaveCount(3)
        ->and($page->items->pluck('resource_id')->all())->toBe(['001', '002', '003'])
        // A kurzor átlátszatlan: az utolsó sort azonosítja, de nem a nyers érték.
        ->and($page->nextCursor)->not->toBeNull();
});

it('a következő oldal pontosan a kurzor után folytatódik', function () {
    $second = audit_page(audit_page()->nextCursor);

    expect($second->items->pluck('resource_id')->all())->toBe(['004', '005', '006']);
});

it('az utolsó oldalon nincs következő kurzor', function () {
    $page = audit_page(audit_page(limit: 9)->nextCursor, 5);

    expect($page->items->pluck('resource_id')->all())->toBe(['010'])
        ->and($page->nextCursor)->toBeNull();
});

it('végigjárva minden elemet egyszer ad', function () {
    $seen = [];
    $cursor = null;

    do {
        $page = audit_page($cursor);
        $seen = array_merge($seen, $page->items->pluck('resource_id')->all());
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe(['001', '002', '003', '004', '005', '006', '007', '008', '009', '010'])
        ->and($seen)->toHaveCount(count(array_unique($seen)));
});

it('közben beszúrt sor nem tol el és nem duplikál', function () {
    // Ez az offset baja: egy közben beszúrt sor miatt a kliens ugyanazt kétszer
    // látja vagy egyet kihagy. Egy fizetéslistán ez nem kozmetikai kérdés.
    $first = audit_page();

    DB::table('audit_logs')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'actor_type' => 'system',
        'action' => 'thing.happened',
        'resource_type' => 'thing',
        'resource_id' => '000',
        'created_at' => now(),
    ]);

    $second = audit_page($first->nextCursor);

    expect($second->items->pluck('resource_id')->all())->toBe(['004', '005', '006'])
        ->and($second->items->pluck('resource_id'))->not->toContain('000');
});

it('értelmetlen limitet nem fogad el', function (int $limit) {
    expect(fn () => audit_page(limit: $limit))->toThrow(InvalidArgumentException::class);
})->with([0, -1, 201, 1_000]);

it('a lapozás a tenant határán belül marad', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(audit_page(limit: 200)->items)->toHaveCount(0);
});

it('a válasz alakja adat, következő kurzor és limit', function () {
    $page = audit_page();

    expect($page->toArray())->toHaveKeys(['data', 'next_cursor', 'limit'])
        ->and($page->toArray()['limit'])->toBe(3)
        ->and($page->toArray()['next_cursor'])->toBeString()
        ->and($page->toArray()['data'])->toHaveCount(3);
});

it('üres halmazon nincs kurzor és nincs elem', function () {
    $page = CursorPage::from(DB::table('audit_logs')->whereRaw('1 = 0'), null, 5, 'resource_id');

    expect($page->items)->toHaveCount(0)
        ->and($page->nextCursor)->toBeNull();
});

it('nem unique kurzoroszlopnál sem veszít el sort', function () {
    // Hat sor azonos rendezési értékkel: a puszta `where col > utolsó` mindet
    // átlépné az adott értéknél, és a végigjárás a hatból hármat adna.
    //
    // Új tenant, mert az audit_logs törölhetetlen — és ez így helyes.
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    foreach (range(1, 6) as $index) {
        DB::table('audit_logs')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $beta->id,
            'actor_type' => 'system',
            'action' => 'thing.happened',
            'resource_type' => 'thing',
            'resource_id' => 'same',
            'created_at' => now(),
        ]);
    }

    $seen = 0;
    $cursor = null;

    do {
        $page = audit_page($cursor);
        $seen += $page->items->count();
        $cursor = $page->nextCursor;
    } while ($cursor !== null);

    expect($seen)->toBe(6);
});

it('az értelmezhetetlen kurzor kérés-hiba, nem üres oldal', function (string $cursor) {
    expect(fn () => audit_page($cursor))->toThrow(InvalidArgumentException::class);
})->with([
    'not base64' => '!!!!',
    'no separator' => 'YWJjZGVm',
]);

it('a kurzor átlátszatlan, nem a nyers érték', function () {
    $cursor = audit_page()->nextCursor;

    expect($cursor)->not->toBe('003')
        ->and($cursor)->not->toContain('003');
});

it('értelmetlen oszlopnevet nem fogad el', function (string $column) {
    expect(fn () => CursorPage::from(DB::table('audit_logs'), null, 5, $column))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'injection' => 'resource_id", (select 1) as "x',
    'uppercase' => 'ResourceId',
    'empty' => '',
]);
